<?php

declare(strict_types=1);

namespace App\Domain\Sms;

/** Default until an ISP connects a real SMS provider: messages stay queued as failed with a clear reason, nothing is lost. */
final class NullGateway implements SmsGateway
{
    public function send(string $msisdn, string $body): void
    {
        throw new SmsFailed('No SMS gateway is configured for this ISP.');
    }
}
