<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        $schema->create('ledger_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 150);
            $table->string('type', 20); // asset|liability|income|expense|equity
            $table->string('party_type', 20)->nullable(); // customer|reseller|money_account|null
            $table->boolean('is_system')->default(false);
        });

        $schema->create('journals', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('type', 30);
            $table->dateTime('posted_at');
            $table->date('business_date');
            $table->string('ref_type', 40)->nullable();
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->string('idempotency_key', 190)->unique();
            $table->char('payload_hash', 64);
            $table->unsignedBigInteger('reversal_of')->nullable()->unique(); // a journal is reversed once
            $table->string('memo', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->index(['business_date', 'type']);
            $table->index(['ref_type', 'ref_id']);
            $table->foreign('reversal_of')->references('id')->on('journals');
        });

        $schema->create('journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('journal_id')->constrained('journals');
            $table->foreignId('account_id')->constrained('ledger_accounts');
            $table->string('party_type', 20)->nullable();
            $table->unsignedBigInteger('party_id')->nullable();
            $table->bigInteger('debit_minor')->default(0);
            $table->bigInteger('credit_minor')->default(0);
            $table->unsignedBigInteger('connection_id')->nullable();
            $table->index(['account_id', 'journal_id']);
            $table->index(['party_type', 'party_id', 'account_id']);
        });
        DB::connection('tenant')->statement('ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_one_side CHECK ((debit_minor > 0 AND credit_minor = 0) OR (credit_minor > 0 AND debit_minor = 0))');

        $schema->create('party_balances', function (Blueprint $table): void {
            $table->foreignId('account_id')->constrained('ledger_accounts');
            $table->string('party_type', 20);
            $table->unsignedBigInteger('party_id');
            $table->bigInteger('balance_minor')->default(0);
            $table->unsignedBigInteger('last_journal_id')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->primary(['account_id', 'party_type', 'party_id']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        $schema->dropIfExists('party_balances');
        $schema->dropIfExists('journal_lines');
        $schema->dropIfExists('journals');
        $schema->dropIfExists('ledger_accounts');
    }
};
