<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Audit rows are never changed or removed (docs/13 §১ #7). Same best-effort rule as the ledger triggers. */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $db = DB::connection('tenant');
        try {
            foreach (['UPDATE', 'DELETE'] as $op) {
                $db->unprepared('CREATE TRIGGER audit_logs_no_'.strtolower($op)." BEFORE {$op} ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit log is append-only'");
            }
        } catch (Throwable $e) {
            Log::warning('Audit append-only triggers not created: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        foreach (['update', 'delete'] as $op) {
            DB::connection('tenant')->unprepared("DROP TRIGGER IF EXISTS audit_logs_no_{$op}");
        }
    }
};
