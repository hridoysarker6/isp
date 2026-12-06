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

        $s->create('migration_batches', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->string('filename', 190);
            $t->string('status', 12)->default('uploaded'); // uploaded | checked | committed | undone
            $t->json('headers');
            $t->json('mapping')->nullable(); // {columns, package_map, status_map, date_format}
            $t->json('summary')->nullable();
            $t->unsignedInteger('row_count')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->dateTime('committed_at')->nullable();
            $t->dateTime('undone_at')->nullable();
            $t->timestamps();
        });

        $s->create('migration_rows', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('batch_id');
            $t->unsignedInteger('row_no'); // line in the source file (header = 1)
            $t->json('raw');
            $t->json('normalized')->nullable();
            $t->json('errors')->nullable();
            $t->json('warnings')->nullable();
            $t->string('status', 10)->default('pending'); // pending | valid | error | imported
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('connection_id')->nullable();
            $t->unique(['batch_id', 'row_no']);
            $t->index(['batch_id', 'status']);
            $t->foreign('batch_id')->references('id')->on('migration_batches');
        });

        // Legacy dues/advances stay here until the financial cut-off; they never enter the ledger before that.
        $s->create('migration_balances', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('batch_id');
            $t->unsignedBigInteger('customer_id');
            $t->bigInteger('amount_minor'); // + = customer owes us, - = advance
            $t->timestamps();
            $t->unique(['batch_id', 'customer_id']);
            $t->foreign('batch_id')->references('id')->on('migration_batches');
            $t->foreign('customer_id')->references('id')->on('customers');
        });
    }

    public function down(): void
    {
        foreach (['migration_balances', 'migration_rows', 'migration_batches'] as $table) {
            Schema::connection('tenant')->dropIfExists($table);
        }
    }
};
