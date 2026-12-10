<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $s = Schema::connection('tenant');

        // One row: the single financial cut-over of this ISP (docs/07 §১০ T0-ক).
        $s->create('migration_cutover', function (Blueprint $t): void {
            $t->unsignedTinyInteger('id')->primary();
            $t->string('status', 12); // done | rolled_back
            $t->date('cutoff_date');
            $t->unsignedSmallInteger('due_in_days');
            $t->unsignedInteger('due_customers')->default(0);
            $t->bigInteger('due_minor')->default(0);
            $t->unsignedInteger('advance_customers')->default(0);
            $t->bigInteger('advance_minor')->default(0);
            $t->unsignedBigInteger('executed_by')->nullable();
            $t->dateTime('executed_at');
            $t->unsignedBigInteger('rolled_back_by')->nullable();
            $t->dateTime('rolled_back_at')->nullable();
            $t->string('rollback_reason', 255)->nullable();
        });

        // What the cut-over wrote for each customer, so a rollback undoes exactly that and nothing else.
        $s->create('migration_cutover_entries', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('customer_id');
            $t->string('kind', 8); // due | advance
            $t->bigInteger('amount_minor');
            $t->unsignedBigInteger('journal_id');
            $t->unsignedBigInteger('invoice_id')->nullable();
            $t->unique('customer_id');
            $t->foreign('customer_id')->references('id')->on('customers');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('migration_cutover_entries');
        Schema::connection('tenant')->dropIfExists('migration_cutover');
    }
};
