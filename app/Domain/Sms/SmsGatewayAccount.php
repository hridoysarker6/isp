<?php

declare(strict_types=1);

namespace App\Domain\Sms;

use App\Domain\Encryption\TenantCipher;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * The ISP's SMS provider details. Parameter values (the API key among them) never go back to the browser, and customer
 * messages are sent only after a test SMS has gone through with exactly what is saved now.
 */
final class SmsGatewayAccount
{
    private const PERMISSION = 'sms.gateway.manage';

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly TenantCipher $cipher,
        private readonly ClockInterface $clock,
    ) {}

    /** @return array{url: string, method: string, format: string, number_format: string, success_text: string, param_names: list<string>, last_test_at: ?string, last_test_ok: ?bool, last_test_message: ?string} */
    public function view(int $actorId): array
    {
        $this->authorizer->ensure($actorId, self::PERMISSION, readOnly: true);
        $row = $this->row();
        $c = $row === null ? null : $this->config($row);

        return [
            'url' => $c['url'] ?? '', 'method' => $c['method'] ?? 'post', 'format' => $c['format'] ?? 'form',
            'number_format' => $c['number_format'] ?? 'international', 'success_text' => $c['success_text'] ?? '',
            'param_names' => $c === null ? [] : array_keys(self::parseParams($c['params'])),
            'last_test_at' => $row?->last_test_at, 'last_test_ok' => $row?->last_test_ok === null ? null : (bool) $row->last_test_ok,
            'last_test_message' => $row?->last_test_message,
        ];
    }

    /** @param array{url: string, method: string, format: string, number_format: string, params?: ?string, success_text?: ?string} $input */
    public function save(int $actorId, array $input): void
    {
        $this->authorizer->ensure($actorId, self::PERMISSION);
        $row = $this->row();
        $old = $row === null ? null : $this->config($row);

        $url = trim($input['url']);
        $parts = parse_url($url);
        if ($parts === false || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === '' || isset($parts['query']) || isset($parts['user'])) {
            throw new PermissionException('Give the address without anything after "?". Put the API key and other values in the parameters.');
        }
        $params = trim((string) ($input['params'] ?? ''));
        if ($params === '') {
            // a blank box keeps the saved values, but never carries a saved key over to another provider's server
            if ($old === null || parse_url($old['url'], PHP_URL_HOST) !== $parts['host']) {
                throw new PermissionException('Type the parameters for this provider.');
            }
            $params = $old['params'];
        }
        $joined = implode("\n", self::parseParams($params));
        if (! str_contains($joined, '{to}') || ! str_contains($joined, '{message}')) {
            throw new PermissionException('The parameters must use {to} for the number and {message} for the text.');
        }

        $config = [
            'url' => $url, 'method' => $input['method'] === 'get' ? 'get' : 'post', 'format' => $input['format'] === 'json' ? 'json' : 'form',
            'number_format' => $input['number_format'] === 'local' ? 'local' : 'international', 'params' => $params,
            'success_text' => trim((string) ($input['success_text'] ?? '')),
        ];
        DB::connection('tenant')->table('sms_gateway')->updateOrInsert(['id' => 1], [
            'config_encrypted' => $this->cipher->encrypt(json_encode($config, JSON_THROW_ON_ERROR)),
            'last_test_at' => null, 'last_test_ok' => null, 'last_test_message' => null, 'updated_by' => $actorId, 'updated_at' => $this->now(),
        ]);
        $this->audit->record($actorId, 'sms.gateway_saved', 'allowed', 'sms_gateway', 1, meta: ['host' => $parts['host']]);
    }

    /**
     * One real SMS to a number the person types. It is sent even in shadow mode, because nobody but that number gets it.
     *
     * @return array{ok: bool, message: string}
     */
    public function test(int $actorId, string $msisdn, HttpSmsGateway $gateway): array
    {
        $this->authorizer->ensure($actorId, self::PERMISSION);
        $row = $this->row() ?? throw new PermissionException('Save the provider details first.');
        try {
            $gateway->dispatch($this->config($row), $msisdn, 'Test SMS from your billing system.');
            $result = ['ok' => true, 'message' => 'The provider accepted the test SMS. Check that it arrived.'];
        } catch (SmsFailed $e) {
            $result = ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 250)];
        }
        DB::connection('tenant')->table('sms_gateway')->where('id', 1)->update(['last_test_at' => $this->now(), 'last_test_ok' => $result['ok'], 'last_test_message' => $result['message']]);
        $this->audit->record($actorId, 'sms.gateway_tested', $result['ok'] ? 'allowed' : 'denied', 'sms_gateway', 1);

        return $result;
    }

    /** @return array{url: string, method: string, format: string, number_format: string, params: string, success_text: string}|null the tested config, for sending */
    public function runtime(): ?array
    {
        $row = $this->row();

        return $row !== null && (bool) $row->last_test_ok ? $this->config($row) : null;
    }

    /**
     * Reads "name=value" lines.
     *
     * @return array<string, string>
     */
    public static function parseParams(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            [$name, $value] = array_pad(explode('=', $line, 2), 2, null);
            if (trim((string) $name) !== '' && $value !== null) {
                $out[trim((string) $name)] = trim($value);
            }
        }

        return $out;
    }

    private function row(): ?stdClass
    {
        return DB::connection('tenant')->table('sms_gateway')->where('id', 1)->first();
    }

    /** @return array{url: string, method: string, format: string, number_format: string, params: string, success_text: string} */
    private function config(stdClass $row): array
    {
        /** @var array{url: string, method: string, format: string, number_format: string, params: string, success_text: string} */
        return json_decode($this->cipher->decrypt((string) $row->config_encrypted), true, 8, JSON_THROW_ON_ERROR);
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
