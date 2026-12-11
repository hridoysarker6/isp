<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a voucher gives: how long it may be online (limit-uptime), an optional data cap, and the router's own hotspot profile (which holds the speed).
        Schema::connection('tenant')->create('voucher_plans', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 80)->unique();
            $t->unsignedBigInteger('price_minor');
            $t->unsignedInteger('uptime_minutes');
            $t->unsignedInteger('data_mb')->nullable();
            $t->string('profile', 60)->default('default');
            $t->boolean('is_active')->default(true);
            $t->dateTime('created_at');
        });

        Schema::connection('tenant')->create('voucher_batches', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('plan_id');
            $t->unsignedBigInteger('router_id');
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('created_by');
            $t->dateTime('created_at');
            $t->foreign('plan_id')->references('id')->on('voucher_plans');
            $t->foreign('router_id')->references('id')->on('routers');
        });

        // A code exists only here until it is sold; the router learns it at the sale, so an unsold code is worth nothing to anyone who guesses it.
        Schema::connection('tenant')->create('vouchers', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('batch_id');
            $t->unsignedBigInteger('plan_id');
            $t->unsignedBigInteger('router_id');
            $t->string('code', 24)->unique();
            $t->string('status', 8)->default('unused'); // unused | sold | void
            $t->unsignedBigInteger('price_minor')->nullable();
            $t->unsignedBigInteger('money_account_id')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('sold_by')->nullable();
            $t->dateTime('sold_at')->nullable();
            $t->string('note', 255)->nullable();
            $t->string('void_reason', 255)->nullable();
            $t->dateTime('created_at');
            $t->index(['plan_id', 'status']);
            $t->index(['status', 'sold_at']);
            $t->foreign('batch_id')->references('id')->on('voucher_batches');
            $t->foreign('plan_id')->references('id')->on('voucher_plans');
            $t->foreign('router_id')->references('id')->on('routers');
        });
    }

    public function down(): void
    {
        foreach (['vouchers', 'voucher_batches', 'voucher_plans'] as $table) {
            Schema::connection('tenant')->dropIfExists($table);
        }
    }
};
