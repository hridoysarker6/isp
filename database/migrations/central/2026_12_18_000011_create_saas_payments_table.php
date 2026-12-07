<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        // What an ISP paid us, one row per payment. The subscription row only says "paid until"; this says how, when and how much.
        Schema::create('saas_payments', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignId('plan_id')->constrained('saas_plans');
            $t->unsignedBigInteger('amount_minor');
            $t->string('method', 20); // cash | bank | bkash | nagad | other
            $t->string('reference', 80)->nullable();
            $t->date('period_start');
            $t->date('period_end');
            $t->string('note', 160)->nullable();
            $t->unsignedBigInteger('recorded_by')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saas_payments');
    }
};
