<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/** Append-only audit trail: who, when, what, result, why (docs/13 §১ #7). */
final class AuditLogger
{
    public function __construct(private readonly ClockInterface $clock) {}

    /** @param array<string, mixed> $meta */
    public function record(
        ?int $userId,
        string $action,
        string $result,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?string $approvalId = null,
        string $via = 'system',
        ?string $reason = null,
        array $meta = [],
        ?string $ip = null,
    ): void {
        DB::connection('tenant')->table('audit_logs')->insert([
            'user_id' => $userId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'result' => $result,
            'approval_id' => $approvalId,
            'via' => $via,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 255),
            'ip' => $ip,
            'meta' => $meta === [] ? null : json_encode($meta, JSON_THROW_ON_ERROR),
            'created_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ]);
    }
}
