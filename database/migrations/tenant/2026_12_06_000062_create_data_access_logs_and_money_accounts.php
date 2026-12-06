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

        // Who looked at a protected value (NID, PPPoE secret, full phone) and why.
        $s->create('data_access_logs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('subject_type', 40);
            $t->unsignedBigInteger('subject_id');
            $t->string('field', 40);
            $t->string('reason', 255)->nullable();
            $t->string('ip', 45)->nullable();
            $t->dateTime('created_at');
            $t->index(['subject_type', 'subject_id']);
            $t->index(['user_id', 'created_at']);
        });

        // Where money physically sits: a drawer, a bKash/Nagad number, a bank account, a collector's hand.
        $s->create('money_accounts', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name', 100);
            $t->string('kind', 12); // cash_drawer | bkash | nagad | rocket | bank | collector
            $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->text('identifier_encrypted')->nullable(); // wallet/bank number, encrypted per ISP
            $t->unsignedBigInteger('ledger_account_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
            $t->index(['kind', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('money_accounts');
        Schema::connection('tenant')->dropIfExists('data_access_logs');
    }
};
