<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Domain\Tenancy\Models\CentralModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $plan_id
 * @property string $status
 * @property Carbon $current_period_start
 * @property Carbon $current_period_end
 * @property ?Carbon $grace_until
 */
class SaasSubscription extends CentralModel
{
    protected $table = 'saas_subscriptions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'current_period_start' => 'date', 'current_period_end' => 'date', 'grace_until' => 'date',
            'readonly_since' => 'datetime', 'canceled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SaasPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SaasPlan::class, 'plan_id');
    }
}
