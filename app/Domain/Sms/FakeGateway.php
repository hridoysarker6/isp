<?php

declare(strict_types=1);

namespace App\Domain\Sms;

/** In-memory gateway for tests. */
final class FakeGateway implements SmsGateway
{
    /** @var list<array{to: string, body: string}> */
    public array $sent = [];

    public bool $down = false;

    public function send(string $msisdn, string $body): void
    {
        if ($this->down) {
            throw new SmsFailed('gateway down');
        }
        $this->sent[] = ['to' => $msisdn, 'body' => $body];
    }
}
