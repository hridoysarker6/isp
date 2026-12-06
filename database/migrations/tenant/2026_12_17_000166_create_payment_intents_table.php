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
        // One row per "pay online" attempt. The amount is fixed here, on our side, when it starts (docs/11 §৫).
        Schema::connection('tenant')->create('payment_intents', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique(); // the reference we hand the provider (merchant_ref)
            $t->unsignedBigInteger('customer_id')->index();
            $t->unsignedBigInteger('connection_id')->nullable()->index();
            $t->string('provider', 20);
            $t->string('mode', 8); // sandbox | live: a sandbox payment never reaches the ledger
            $t->unsignedBigInteger('amount_minor');
            $t->string('status', 16)->default('created'); // created | redirected | pending | succeeded | test_succeeded | failed | expired
            $t->string('flag', 20)->nullable(); // amount_mismatch | late_success
            $t->string('provider_ref', 120)->nullable();
            $t->string('provider_trx_id', 80)->nullable();
            $t->text('redirect_url')->nullable();
            $t->string('failure_reason', 160)->nullable();
            $t->unsignedBigInteger('payment_id')->nullable();
            $t->unsignedBigInteger('paid_minor')->nullable();
            $t->dateTime('expires_at');
            $t->dateTime('completed_at')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
            $t->index(['status', 'created_at']);
            $t->index(['connection_id', 'provider', 'status']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('payment_intents');
    }
};
