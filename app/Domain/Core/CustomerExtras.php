<?php

declare(strict_types=1);

namespace App\Domain\Core;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\ScopedQuery;
use App\Domain\Service\ConnectionStateService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;

/** Things that hang off a customer: tags, payment numbers, KYC files, and one connection's own page. */
final class CustomerExtras
{
    public const METHODS = ['bkash', 'nagad', 'rocket', 'bank'];

    public const KINDS = ['nid_front', 'nid_back', 'photo', 'other'];

    private const MAX_BYTES = 5_242_880;

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ScopedQuery $scoped,
        private readonly ClockInterface $clock,
        private readonly ConnectionStateService $service,
    ) {}

    /** @param list<string> $tags */
    public function setTags(int $actorId, int $customerId, array $tags): void
    {
        $this->authorizer->ensure($actorId, 'customers.edit');
        $this->visible($actorId, $customerId, 'customers.edit');
        $clean = array_values(array_unique(array_filter(array_map(fn (string $t): string => mb_substr(trim($t), 0, 30), $tags), fn (string $t): bool => $t !== '')));
        if (count($clean) > 20) {
            throw new PermissionException('A customer can have at most 20 tags.');
        }
        DB::connection('tenant')->table('customers')->where('id', $customerId)->update(['tags' => json_encode($clean, JSON_UNESCAPED_UNICODE), 'updated_at' => $this->now()]);
        $this->audit->record($actorId, 'customer.tags_changed', 'allowed', 'customer', $customerId, meta: ['tags' => $clean]);
    }

    public function addPaymentNumber(int $actorId, int $customerId, string $method, string $number, ?string $label = null): void
    {
        $this->authorizer->ensure($actorId, 'customers.edit');
        $this->visible($actorId, $customerId, 'customers.edit');
        if (! in_array($method, self::METHODS, true)) {
            throw new PermissionException('Payment method must be bkash, nagad, rocket or bank.');
        }
        $clean = $method === 'bank' ? trim($number) : (PhoneNumber::normalize($number) ?? throw new PermissionException('Mobile wallet number must be a Bangladesh mobile number.'));
        if ($clean === '') {
            throw new PermissionException('Number is required.');
        }
        $db = DB::connection('tenant');
        if ($db->table('customer_payment_numbers')->where('customer_id', $customerId)->where('method', $method)->where('number', $clean)->exists()) {
            throw new PermissionException('That number is already saved for this customer.');
        }
        $id = (int) $db->table('customer_payment_numbers')->insertGetId([
            'customer_id' => $customerId, 'method' => $method, 'number' => $clean, 'label' => $label === '' ? null : $label, 'created_at' => $this->now(),
        ]);
        $this->audit->record($actorId, 'customer.payment_number_added', 'allowed', 'customer', $customerId, meta: ['method' => $method, 'id' => $id]);
    }

    public function removePaymentNumber(int $actorId, int $customerId, int $id): void
    {
        $this->authorizer->ensure($actorId, 'customers.edit');
        $this->visible($actorId, $customerId, 'customers.edit');
        DB::connection('tenant')->table('customer_payment_numbers')->where('id', $id)->where('customer_id', $customerId)->delete();
        $this->audit->record($actorId, 'customer.payment_number_removed', 'allowed', 'customer', $customerId, meta: ['id' => $id]);
    }

    /** @return array<int, array{id: int, method: string, number: string, label: string|null}> */
    public function paymentNumbers(int $actorId, int $customerId): array
    {
        $this->visible($actorId, $customerId, 'customers.view');

        return DB::connection('tenant')->table('customer_payment_numbers')->where('customer_id', $customerId)->orderBy('id')->get()
            ->map(fn ($r): array => ['id' => (int) $r->id, 'method' => (string) $r->method, 'number' => (string) $r->number, 'label' => $r->label])->values()->all();
    }

    public function uploadDocument(int $actorId, int $customerId, string $kind, UploadedFile $file): int
    {
        $this->authorizer->ensure($actorId, 'customers.edit');
        $this->visible($actorId, $customerId, 'customers.edit');
        if (! in_array($kind, self::KINDS, true)) {
            throw new PermissionException('Unknown document kind.');
        }
        $ext = mb_strtolower($file->getClientOriginalExtension());
        $size = (int) $file->getSize();
        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'pdf'], true) || $size <= 0 || $size > self::MAX_BYTES) {
            throw new PermissionException('Upload a JPG, PNG or PDF of at most 5 MB.');
        }
        $path = $file->storeAs("kyc/{$customerId}", Str::uuid().'.'.$ext, 'tenant');
        if ($path === false) {
            throw new PermissionException('The file could not be saved.');
        }
        $id = (int) DB::connection('tenant')->table('customer_documents')->insertGetId([
            'customer_id' => $customerId, 'kind' => $kind, 'path' => $path, 'original_name' => mb_substr($file->getClientOriginalName(), 0, 190),
            'mime' => $ext === 'pdf' ? 'application/pdf' : ($ext === 'png' ? 'image/png' : 'image/jpeg'), 'size_bytes' => $size,
            'uploaded_by' => $actorId, 'created_at' => $this->now(),
        ]);
        $this->audit->record($actorId, 'customer.kyc_uploaded', 'allowed', 'customer', $customerId, meta: ['kind' => $kind, 'document' => $id]);

        return $id;
    }

    /** @return array<int, array<string, mixed>> */
    public function documents(int $actorId, int $customerId): array
    {
        $this->authorizer->ensure($actorId, 'customers.kyc.view', readOnly: true);
        $this->visible($actorId, $customerId, 'customers.view');

        return DB::connection('tenant')->table('customer_documents')->where('customer_id', $customerId)->orderByDesc('id')->get()->map(fn ($d): array => [
            'id' => (int) $d->id, 'kind' => (string) $d->kind, 'name' => (string) $d->original_name, 'mime' => (string) $d->mime,
            'size_bytes' => (int) $d->size_bytes, 'approved' => $d->approved_at !== null, 'created_at' => (string) $d->created_at,
        ])->values()->all();
    }

    public function approveDocument(int $actorId, int $customerId, int $documentId): void
    {
        $this->authorizer->ensure($actorId, 'customers.kyc.approve');
        $this->visible($actorId, $customerId, 'customers.view');
        $n = DB::connection('tenant')->table('customer_documents')->where('id', $documentId)->where('customer_id', $customerId)->whereNull('approved_at')
            ->update(['approved_by' => $actorId, 'approved_at' => $this->now()]);
        if ($n === 0) {
            throw new PermissionException('Document not found or already approved.');
        }
        $this->audit->record($actorId, 'customer.kyc_approved', 'allowed', 'customer', $customerId, meta: ['document' => $documentId]);
    }

    /**
     * Opening a KYC file is itself an audited event.
     *
     * @return array{path: string, name: string, mime: string}
     */
    public function openDocument(int $actorId, int $customerId, int $documentId): array
    {
        $this->authorizer->ensure($actorId, 'customers.kyc.view', readOnly: true);
        $this->visible($actorId, $customerId, 'customers.view');
        $d = DB::connection('tenant')->table('customer_documents')->where('id', $documentId)->where('customer_id', $customerId)->first()
            ?? throw new PermissionException('Document not found.');
        if (! Storage::disk('tenant')->exists((string) $d->path)) {
            throw new PermissionException('The file is missing from storage.');
        }
        $this->audit->record($actorId, 'customer.kyc_viewed', 'allowed', 'customer', $customerId, meta: ['document' => $documentId]);

        return ['path' => Storage::disk('tenant')->path((string) $d->path), 'name' => (string) $d->original_name, 'mime' => (string) $d->mime];
    }

    /** @return array<string, mixed> */
    public function connection(int $actorId, int $customerId, int $connectionId): array
    {
        $this->visible($actorId, $customerId, 'customers.view');
        $db = DB::connection('tenant');
        $c = $db->table('connections')->join('packages', 'packages.id', '=', 'connections.package_id')
            ->where('connections.id', $connectionId)->where('connections.customer_id', $customerId)
            ->first(['connections.*', 'packages.name as package_name', 'packages.price_minor', 'packages.speed_down_kbps as download_kbps', 'packages.speed_up_kbps as upload_kbps'])
            ?? throw new PermissionException('Connection not found.');
        $pop = $c->pop_id === null ? null : $db->table('pops')->where('id', $c->pop_id)->value('name');
        $customer = $db->table('customers')->where('id', $customerId)->first(['id', 'code', 'name']);

        return [
            'id' => (int) $c->id, 'customer' => ['id' => (int) ($customer->id ?? 0), 'code' => $customer->code ?? '', 'name' => $customer->name ?? ''],
            'type' => $c->type, 'status' => $c->status, 'service_level' => $c->service_level, 'pppoe_username' => $c->pppoe_username,
            'has_password' => $c->pppoe_password_encrypted !== null, 'static_ip' => $c->static_ip, 'mac_address' => $c->mac_address,
            'package' => $c->package_name, 'price_minor' => (int) $c->price_minor, 'download_kbps' => (int) $c->download_kbps, 'upload_kbps' => (int) $c->upload_kbps,
            'billing_type' => $c->billing_type, 'billing_cycle' => $c->billing_cycle, 'billing_day' => $c->billing_day,
            'next_bill_date' => $c->next_bill_date, 'paid_until' => $c->paid_until, 'expires_on' => $c->expires_on,
            'pop' => $pop, 'installation_fee_minor' => (int) $c->installation_fee_minor, 'activated_at' => $c->activated_at, 'created_at' => (string) $c->created_at,
        ];
    }

    public function setConnectionStatus(int $actorId, int $customerId, int $connectionId, string $status): void
    {
        $this->authorizer->ensure($actorId, 'customers.edit');
        $this->visible($actorId, $customerId, 'customers.edit');
        if (! in_array($status, ['active', 'paused', 'terminated'], true)) {
            throw new PermissionException('Connection status must be active, paused or terminated.');
        }
        DB::connection('tenant')->transaction(function () use ($actorId, $customerId, $connectionId, $status): void {
            $db = DB::connection('tenant');
            $row = $db->table('connections')->where('id', $connectionId)->where('customer_id', $customerId)->lockForUpdate()->first()
                ?? throw new PermissionException('Connection not found.');
            if ($row->status === 'terminated') {
                throw new PermissionException('A terminated connection cannot be changed.');
            }
            if ($row->status === $status) {
                return;
            }
            $now = $this->now();
            $db->table('connections')->where('id', $connectionId)->update([
                'status' => $status, 'activated_at' => $status === 'active' && $row->activated_at === null ? $now : $row->activated_at,
                'terminated_at' => $status === 'terminated' ? $now : null, 'state_version' => (int) $row->state_version + 1, 'updated_at' => $now,
            ]);
            $this->audit->record($actorId, 'connection.status_changed', 'allowed', 'connection', $connectionId, meta: ['from' => $row->status, 'to' => $status]);
            $this->service->reevaluate($connectionId, 'manual', $actorId); // the engine decides what the line should now be
        });
    }

    private function visible(int $actorId, int $customerId, string $permission): void
    {
        $q = DB::connection('tenant')->table('customers')->where('id', $customerId);
        if ($this->scoped->apply($q, $actorId, $permission)->doesntExist()) {
            throw new PermissionException('Customer not found.');
        }
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
