<?php

declare(strict_types=1);

namespace App\Domain\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Sends through the HTTP API of whichever provider the ISP has an account with. Bangladeshi providers differ only in
 * the address and the parameter names, so the ISP supplies those and `{to}` / `{message}` mark where our text goes.
 */
final class HttpSmsGateway implements SmsGateway
{
    public function __construct(private readonly SmsGatewayAccount $account, private readonly HostResolver $hosts) {}

    public function send(string $msisdn, string $body): void
    {
        $config = $this->account->runtime() ?? throw new SmsFailed('No SMS gateway is configured for this ISP.');
        $this->dispatch($config, $msisdn, $body);
    }

    /** @param array{url: string, method: string, format: string, number_format: string, params: string, success_text: string} $config */
    public function dispatch(array $config, string $msisdn, string $body): void
    {
        $host = (string) parse_url($config['url'], PHP_URL_HOST);
        $ip = $this->hosts->publicIp($host) ?? throw new SmsFailed('The provider address cannot be reached from this server.');
        $port = parse_url($config['url'], PHP_URL_PORT) ?: (str_starts_with($config['url'], 'https://') ? 443 : 80);

        $params = [];
        foreach (SmsGatewayAccount::parseParams($config['params']) as $name => $value) {
            $params[$name] = strtr($value, ['{to}' => self::number($msisdn, $config['number_format']), '{message}' => $body]);
        }

        // no redirects, and the connection is pinned to the address that was just checked
        $request = Http::timeout(20)->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]]]);
        try {
            $response = match (true) {
                $config['method'] === 'get' => $request->get($config['url'], $params),
                $config['format'] === 'json' => $request->asJson()->post($config['url'], $params),
                default => $request->asForm()->post($config['url'], $params),
            };
        } catch (ConnectionException) {
            // the exception text holds the full address, API key included, so it is not passed on
            throw new SmsFailed('Could not reach the SMS provider.');
        }

        if (! $response->successful()) {
            throw new SmsFailed('The SMS provider answered with HTTP '.$response->status().'.');
        }
        if ($config['success_text'] !== '' && ! str_contains($response->body(), $config['success_text'])) {
            $secrets = array_filter(array_values($params), fn (string $v): bool => strlen($v) >= 6);

            throw new SmsFailed('The SMS provider did not accept the message: '.mb_substr(str_replace($secrets, '***', $response->body()), 0, 150));
        }
    }

    /** 8801XXXXXXXXX or 01XXXXXXXXX, whichever the provider wants. */
    public static function number(string $msisdn, string $format): string
    {
        $digits = (string) preg_replace('/\D/', '', $msisdn);
        $local = str_starts_with($digits, '880') ? '0'.substr($digits, 3) : $digits;

        return $format === 'local' ? $local : '88'.$local;
    }
}
