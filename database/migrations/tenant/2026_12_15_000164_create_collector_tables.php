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
        // A field collector: one login, one cash account (where the cash they hold shows in the ledger), one cash limit.
        Schema::create('collectors', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->unsignedBigInteger('money_account_id')->unique();
            $t->bigInteger('cash_limit_minor')->default(0); // 0 = no limit
            $t->string('status', 10)->default('active');    // active | suspended
            $t->timestamps();
        });

        // Whose customers a collector may take cash from. One customer has one collector.
        Schema::create('collector_assignments', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('collector_user_id')->index();
            $t->unsignedBigInteger('customer_id')->unique();
            $t->string('route', 60)->nullable();
            $t->dateTime('created_at')->nullable();
        });

        // Cash handed over to the ISP. The collector counts and submits; a second person approves and says where it went.
        Schema::create('settlements', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('money_account_id');
            $t->bigInteger('expected_minor');
            $t->bigInteger('submitted_minor');
            $t->bigInteger('difference_minor');
            $t->string('status', 10)->default('submitted'); // submitted | approved | disputed
            $t->string('note', 255)->nullable();
            $t->dateTime('submitted_at');
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->unsignedBigInteger('to_money_account_id')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->string('decision_note', 255)->nullable();
            $t->index(['status', 'submitted_at']);
        });

        // A phone sends what it collected offline in one batch; sending it again changes nothing.
        Schema::create('offline_sync_batches', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->uuid('client_batch_uuid')->unique();
            $t->char('payload_hash', 64);
            $t->json('result');
            $t->dateTime('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_sync_batches');
        Schema::dropIfExists('settlements');
        Schema::dropIfExists('collector_assignments');
        Schema::dropIfExists('collectors');
    }
};
