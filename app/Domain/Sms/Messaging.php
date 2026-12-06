<?php

declare(strict_types=1);

namespace App\Domain\Sms;

use App\Domain\Billing\BusinessClock;
use App\Domain\OperatingMode\SideEffectGuard;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Settings\SettingsResolver;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * SMS outbox (docs/08 §২.১১): services only queue; `deliver` sends. Credits are counted per segment, quiet hours delay
 * non-urgent messages, and in shadow mode the SideEffectGuard keeps everything from leaving the system.
 */
final class Messaging
{
    public const MAX_ATTEMPTS = 3;

    /** Built-in Bangla texts; an ISP can override any of them in sms_templates. */
    private const DEFAULTS = [
        'invoice_issued' => 'প্রিয় {name}, আপনার ইনভয়েস {invoice_no} এর পরিমাণ ৳{amount}। পরিশোধের শেষ তারিখ {due}।',
        'payment_received' => 'প্রিয় {name}, আপনার ৳{amount} পেমেন্ট গ্রহণ করা হয়েছে। রসিদ {receipt_no}। ধন্যবাদ।',
        'recharge_applied' => 'প্রিয় {name}, আপনার সংযোগ {expires} পর্যন্ত চালু থাকবে। ধন্যবাদ।',
        'due_reminder' => 'প্রিয় {name}, আপনার ৳{amount} বিল {due} তারিখে প্রদেয়। অনুগ্রহ করে পরিশোধ করুন।',
        'expiry_reminder' => 'প্রিয় {name}, আপনার সংযোগের মেয়াদ {expires} তারিখে শেষ হবে। রিচার্জ করুন।',
        'need_more' => 'প্রিয় {name}, রিচার্জের জন্য আরও ৳{short} প্রয়োজন।',
        'pre_restrict_warning' => 'প্রিয় {name}, বকেয়া ৳{amount} পরিশোধ না হলে কাল আপনার লাইন সীমিত করা হবে। এখনই পরিশোধ করুন: {pay_url}',
        'restricted' => 'প্রিয় {name}, বকেয়ার কারণে আপনার লাইন সীমিত করা হয়েছে। বিল দিন: {pay_url} পরিশোধ করলে ১–২ মিনিটে চালু হবে।',
        'disabled' => 'প্রিয় {name}, বকেয়ার কারণে আপনার সংযোগ বন্ধ করা হয়েছে। চালু করতে বিল দিন: {pay_url}',
        'reactivated' => 'প্রিয় {name}, আপনার সংযোগ চালু হয়েছে। লাইন না এলে রাউটার একবার বন্ধ করে চালু করুন।',
        'partial_restore' => 'প্রিয় {name}, আংশিক পেমেন্টে আপনার সংযোগ {until} পর্যন্ত চালু করা হয়েছে। বাকি বিল তার মধ্যে দিন।',
        'blocked_other_reason' => 'প্রিয় {name}, আপনার পেমেন্ট গৃহীত হয়েছে। তবে সংযোগ অন্য কারণে বন্ধ আছে, অনুগ্রহ করে যোগাযোগ করুন।',
        'promise_noted' => 'প্রিয় {name}, আপনার সংযোগ {until} পর্যন্ত চালু রাখা হলো। এর মধ্যে বকেয়া পরিশোধ করুন।',
    ];

    public function __construct(
        private readonly SettingsResolver $settings,
        private readonly SideEffectGuard $guard,
        private readonly SmsGateway $gateway,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly BusinessClock $clock,
    ) {}

    /** @return array<string, string> code => text, defaults overlaid with the ISP's own */
    public function templates(): array
    {
        $own = DB::connection('tenant')->table('sms_templates')->where('is_active', true)->pluck('body', 'code')->all();

        return array_replace(self::DEFAULTS, $own);
    }

    public function saveTemplate(int $actorId, string $code, string $body): void
    {
        $this->authorizer->ensure($actorId, 'sms.templates.edit');
        if (! array_key_exists($code, self::DEFAULTS) || mb_strlen(trim($body)) < 5 || mb_strlen($body) > 500) {
            throw new PermissionException('Unknown template, or the text is empty or too long.');
        }
        $now = $this->clock->nowUtc();
        DB::connection('tenant')->table('sms_templates')->updateOrInsert(['code' => $code], ['name' => $code, 'body' => $body, 'is_active' => true, 'updated_at' => $now, 'created_at' => $now]);
        $this->audit->record($actorId, 'sms.template_saved', 'allowed', 'sms_template', null, meta: ['code' => $code]);
    }

    /**
     * Queues a text for a customer. The dedupe key makes a repeated trigger (a retried job, a second run) send once.
     *
     * @param  array<string, string>  $vars
     */
    public function queue(int $customerId, string $template, array $vars, ?string $dedupeKey = null, bool $urgent = false): ?int
    {
        if (! $this->settings->bool('sms.enabled')) {
            return null;
        }
        $db = DB::connection('tenant');
        $customer = $db->table('customers')->where('id', $customerId)->first();
        if ($customer === null || $customer->phone === null || $customer->phone === '') {
            return null;
        }
        if ($dedupeKey !== null && $db->table('sms_messages')->where('dedupe_key', $dedupeKey)->exists()) {
            return null;
        }
        $text = $this->templates()[$template] ?? throw new PermissionException("Unknown SMS template {$template}.");
        $vars += ['name' => (string) $customer->name];
        foreach ($vars as $k => $v) {
            $text = str_replace('{'.$k.'}', $v, $text);
        }

        return (int) $db->table('sms_messages')->insertGetId([
            'customer_id' => $customerId, 'to_msisdn' => $customer->phone, 'template_code' => $template, 'body' => $text, 'segments' => self::segments($text),
            'status' => 'queued', 'dedupe_key' => $dedupeKey, 'send_after' => $urgent ? $this->clock->nowUtc() : $this->afterQuietHours(), 'created_at' => $this->clock->nowUtc(),
        ]);
    }

    /**
     * Sends what is due.
     *
     * @return array{sent: int, failed: int, held: int, shadow: int}
     */
    public function deliver(int $limit = 100): array
    {
        $db = DB::connection('tenant');
        $out = ['sent' => 0, 'failed' => 0, 'held' => 0, 'shadow' => 0];
        $due = $db->table('sms_messages')->where('status', 'queued')->where('send_after', '<=', $this->clock->nowUtc())->orderBy('id')->limit($limit)->get();
        foreach ($due as $m) {
            if ($this->balance() < (int) $m->segments) {
                $db->table('sms_messages')->where('id', $m->id)->update(['status' => 'held', 'last_error' => 'Not enough SMS credit.']);
                $out['held']++;

                continue;
            }
            try {
                $sent = $this->guard->run('sms', 'send', ['to' => $m->to_msisdn, 'template' => $m->template_code, 'body' => $m->body], function () use ($m): bool {
                    $this->gateway->send((string) $m->to_msisdn, (string) $m->body);

                    return true;
                });
            } catch (SmsFailed $e) {
                $attempts = (int) $m->attempts + 1;
                $db->table('sms_messages')->where('id', $m->id)->update(['status' => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'queued', 'attempts' => $attempts,
                    'last_error' => mb_substr($e->getMessage(), 0, 250), 'send_after' => $this->clock->nowUtcPlus('+10 minutes')]);
                $out['failed']++;

                continue;
            }
            if ($sent === null) {
                $db->table('sms_messages')->where('id', $m->id)->update(['status' => 'skipped_shadow']);
                $out['shadow']++;

                continue;
            }
            $db->table('sms_messages')->where('id', $m->id)->update(['status' => 'sent', 'sent_at' => $this->clock->nowUtc()]);
            $db->table('sms_credit_ledger')->insert(['delta' => -(int) $m->segments, 'reason' => 'sent', 'message_id' => $m->id, 'created_at' => $this->clock->nowUtc()]);
            $out['sent']++;
        }

        return $out;
    }

    /** Releases messages that were held for lack of credit, after a top-up. */
    public function topUp(int $actorId, int $segments): void
    {
        $this->authorizer->ensure($actorId, 'sms.credit.topup');
        if ($segments < 1 || $segments > 1_000_000) {
            throw new PermissionException('Top-up must be between 1 and 1,000,000 messages.');
        }
        DB::connection('tenant')->table('sms_credit_ledger')->insert(['delta' => $segments, 'reason' => 'top-up', 'created_at' => $this->clock->nowUtc()]);
        DB::connection('tenant')->table('sms_messages')->where('status', 'held')->update(['status' => 'queued', 'last_error' => null]);
        $this->audit->record($actorId, 'sms.credit_topup', 'allowed', null, null, meta: ['segments' => $segments]);
    }

    public function balance(): int
    {
        return (int) DB::connection('tenant')->table('sms_credit_ledger')->sum('delta');
    }

    /** One segment is 160 plain characters or 70 when the text has Bangla (or any non-ASCII). */
    public static function segments(string $text): int
    {
        $len = mb_strlen($text);
        $plain = preg_match('/^[\x20-\x7E\n]*$/', $text) === 1;
        $per = $plain ? 160 : 70;

        return max(1, intdiv($len + $per - 1, $per));
    }

    /** @return array<int, array<string, mixed>> */
    public function recent(int $actorId, int $limit = 50): array
    {
        $this->authorizer->ensure($actorId, 'sms.logs.view', readOnly: true);

        return DB::connection('tenant')->table('sms_messages')->orderByDesc('id')->limit($limit)
            ->get(['id', 'to_msisdn', 'template_code', 'body', 'segments', 'status', 'last_error', 'created_at', 'sent_at'])->map(fn ($r): array => (array) $r)->all();
    }

    private function afterQuietHours(): string
    {
        $now = CarbonImmutable::instance($this->clock->now())->setTimezone(new DateTimeZone(BusinessClock::TIMEZONE));
        $from = $this->settings->int('sms.quiet.start_hour');
        $to = $this->settings->int('sms.quiet.end_hour');
        $h = (int) $now->format('G');
        $quiet = $from > $to ? ($h >= $from || $h < $to) : ($h >= $from && $h < $to);
        if (! $quiet || $from === $to) {
            return $this->clock->nowUtc();
        }
        $at = $now->setTime($to, 0);
        if ($at->lessThanOrEqualTo($now)) {
            $at = $at->addDay();
        }

        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
