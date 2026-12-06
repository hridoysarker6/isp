<?php

declare(strict_types=1);

namespace App\Domain\Sms;

/** The provider that really sends an SMS. Throws SmsFailed when it could not. */
interface SmsGateway
{
    public function send(string $msisdn, string $body): void;
}
