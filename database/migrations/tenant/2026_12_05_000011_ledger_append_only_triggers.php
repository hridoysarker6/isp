<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * DB-level append-only guard (docs/08). Creating triggers needs extra privileges
 * when binary logging is on, so a failure here is logged, not fatal: the model
 * guards and the nightly verifier still apply.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $db = DB::connection('tenant');
        try {
            foreach (['journals', 'journal_lines'] as $table) {
                foreach (['UPDATE', 'DELETE'] as $op) {
                    $db->unprepared("CREATE TRIGGER {$table}_no_".strtolower($op)." BEFORE {$op} ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger is append-only'");
                }
            }
        } catch (Throwable $e) {
            Log::warning('Ledger append-only triggers not created: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        $db = DB::connection('tenant');
        foreach (['journals', 'journal_lines'] as $table) {
            foreach (['update', 'delete'] as $op) {
                $db->unprepared("DROP TRIGGER IF EXISTS {$table}_no_{$op}");
            }
        }
    }
};
