<?php

declare(strict_types=1);

namespace App\Domain\Migration;

use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\FieldMask;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The shadow-period comparison (docs/07 §৮, §৯): does what we hold match what the old software told us, and where would
 * our rules treat a customer differently from the old software. Reads only; nothing here changes a customer or a router.
 */
final class MigrationParity
{
    /** Share of customers whose treatment may differ before the report says "not yet". */
    public const TOLERANCE_PERCENT = 5.0;

    /** An active customer owing at least this many months of their package is flagged. */
    public const BIG_DUES_MONTHS = 2;

    public const LISTS = ['disabled_without_dues', 'active_with_big_dues', 'left_with_dues'];

    public function __construct(private readonly Authorizer $authorizer) {}

    /** @return array<string, mixed> */
    public function report(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'migration.run', readOnly: true);
        $db = DB::connection('tenant');
        $batches = $db->table('migration_batches')->where('status', 'committed')->get();
        $source = ['valid' => 0, 'due_minor' => 0, 'advance_minor' => 0, 'by_package' => []];
        foreach ($batches as $b) {
            $sum = json_decode((string) $b->summary, true) ?: [];
            $source['valid'] += (int) ($sum['valid'] ?? 0);
            $source['due_minor'] += (int) ($sum['due_minor'] ?? 0);
            $source['advance_minor'] += (int) ($sum['advance_minor'] ?? 0);
            foreach (($sum['by_package'] ?? []) as $pkg => $n) {
                $source['by_package'][(int) $pkg] = ($source['by_package'][(int) $pkg] ?? 0) + (int) $n;
            }
        }
        $ids = $this->batchIds();

        $imported = $ids === [] ? collect() : $db->table('migration_rows')->whereIn('batch_id', $ids)->where('status', 'imported')->get(['customer_id', 'connection_id']);
        $customerIds = $imported->pluck('customer_id')->all();
        $ours = [
            'customers' => count($customerIds),
            'active' => $customerIds === [] ? 0 : $db->table('customers')->whereIn('id', $customerIds)->where('status', 'active')->count(),
            'due_minor' => $ids === [] ? 0 : (int) $db->table('migration_balances')->whereIn('batch_id', $ids)->where('amount_minor', '>', 0)->sum('amount_minor'),
            'advance_minor' => $ids === [] ? 0 : -(int) $db->table('migration_balances')->whereIn('batch_id', $ids)->where('amount_minor', '<', 0)->sum('amount_minor'),
            'by_package' => [],
        ];
        $connIds = $imported->pluck('connection_id')->filter()->all();
        if ($connIds !== []) {
            $ours['by_package'] = $db->table('connections')->whereIn('id', $connIds)->selectRaw('package_id, COUNT(*) as n')->groupBy('package_id')->pluck('n', 'package_id')
                ->map(fn ($n): int => (int) $n)->all();
        }
        $packages = $db->table('packages')->pluck('name', 'id');
        $byPackage = [];
        foreach (array_unique([...array_keys($source['by_package']), ...array_keys($ours['by_package'])]) as $pid) {
            $a = (int) ($source['by_package'][$pid] ?? 0);
            $b = (int) ($ours['by_package'][$pid] ?? 0);
            $byPackage[] = ['package' => (string) ($packages[$pid] ?? '#'.$pid), 'source' => $a, 'ours' => $b, 'ok' => $a === $b];
        }

        $lists = [];
        foreach (self::LISTS as $kind) {
            $lists[$kind] = $this->listQuery($kind, $ids)->count();
        }
        $differ = $lists['disabled_without_dues'] + $lists['active_with_big_dues'];
        $rate = $ours['customers'] === 0 ? 0.0 : round($differ * 100 / $ours['customers'], 2);

        $checks = [
            'customers' => ['source' => $source['valid'], 'ours' => $ours['customers'], 'ok' => $source['valid'] === $ours['customers']],
            'due_minor' => ['source' => $source['due_minor'], 'ours' => $ours['due_minor'], 'ok' => $source['due_minor'] === $ours['due_minor']],
            'advance_minor' => ['source' => $source['advance_minor'], 'ours' => $ours['advance_minor'], 'ok' => $source['advance_minor'] === $ours['advance_minor']],
        ];

        return [
            'has_data' => $ids !== [], 'batches' => count($ids), 'balance_customers' => $ids === [] ? 0 : $db->table('migration_balances')->whereIn('batch_id', $ids)->where('amount_minor', '!=', 0)->count(), 'checks' => $checks, 'by_package' => $byPackage, 'active' => $ours['active'],
            'lists' => $lists, 'differ_percent' => $rate, 'tolerance_percent' => self::TOLERANCE_PERCENT,
            'billing_ok' => $rate <= self::TOLERANCE_PERCENT,
            'counts_ok' => $ids !== [] && $checks['customers']['ok'] && $checks['due_minor']['ok'] && $checks['advance_minor']['ok'] && ! in_array(false, array_column($byPackage, 'ok'), true),
        ];
    }

    /**
     * One row per customer on a list, ready for the page (first rows) or a CSV (all rows).
     *
     * @return list<array<string, mixed>>
     */
    public function rows(int $actorId, string $kind, int $limit = 50): array
    {
        $this->authorizer->ensure($actorId, 'migration.run', readOnly: true);
        if (! in_array($kind, self::LISTS, true)) {
            throw new MigrationException('Unknown list.');
        }
        $ids = $this->batchIds();

        return array_values($this->listQuery($kind, $ids)->orderBy('customers.code')->limit($limit)->get([
            'customers.code', 'customers.name', 'customers.phone', 'packages.name as package', 'packages.price_minor', 'migration_balances.amount_minor as balance_minor',
        ])->map(fn (stdClass $r): array => [
            'code' => $r->code, 'name' => $r->name, 'phone' => FieldMask::phone((string) $r->phone), 'package' => $r->package,
            'price_minor' => (int) $r->price_minor, 'balance_minor' => (int) $r->balance_minor,
        ])->all());
    }

    /** @return list<int> */
    private function batchIds(): array
    {
        return array_values(array_map('intval', DB::connection('tenant')->table('migration_batches')->where('status', 'committed')->pluck('id')->all()));
    }

    /** @param  list<int|string>  $batchIds */
    private function listQuery(string $kind, array $batchIds): Builder
    {
        $q = DB::connection('tenant')->table('migration_rows')
            ->join('customers', 'customers.id', '=', 'migration_rows.customer_id')
            ->join('connections', 'connections.id', '=', 'migration_rows.connection_id')
            ->join('packages', 'packages.id', '=', 'connections.package_id')
            ->leftJoin('migration_balances', fn ($j) => $j->on('migration_balances.customer_id', '=', 'customers.id')->whereIn('migration_balances.batch_id', $batchIds === [] ? [0] : $batchIds))
            ->whereIn('migration_rows.batch_id', $batchIds === [] ? [0] : $batchIds)->where('migration_rows.status', 'imported');
        $bal = 'COALESCE(migration_balances.amount_minor, 0)';

        return match ($kind) {
            // the old software had switched them off, yet they owe nothing: our rules would not restrict them
            'disabled_without_dues' => $q->where('connections.status', 'paused')->whereRaw("{$bal} <= 0"),
            // the old software kept them on while they owe a lot: our ladder would act
            'active_with_big_dues' => $q->where('connections.status', 'active')->whereRaw("{$bal} >= packages.price_minor * ?", [self::BIG_DUES_MONTHS]),
            'left_with_dues' => $q->where('customers.status', 'left')->whereRaw("{$bal} > 0"),
            default => throw new MigrationException('Unknown list.'),
        };
    }
}
