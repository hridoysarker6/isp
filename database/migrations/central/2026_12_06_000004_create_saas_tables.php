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
        Schema::create('saas_plans', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name', 80);
            $t->unsignedBigInteger('price_minor')->default(0);
            $t->string('billing_period', 10)->default('monthly'); // monthly | yearly
            $t->unsignedInteger('included_customers')->default(0);
            $t->unsignedBigInteger('extra_customer_price_minor')->default(0);
            $t->json('limits')->nullable(); // {"staff": 5, "routers": 3, "sms": 1000}
            $t->json('features')->nullable();
            $t->boolean('is_active')->default(true);
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });

        Schema::create('saas_subscriptions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
            $t->foreignId('plan_id')->constrained('saas_plans');
            $t->string('status', 12); // trialing | active | past_due | readonly | canceled
            $t->date('current_period_start');
            $t->date('current_period_end');
            $t->date('grace_until')->nullable();
            $t->dateTime('readonly_since')->nullable();
            $t->dateTime('canceled_at')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
            $t->index(['status', 'current_period_end']);
        });

        Schema::create('saas_usage_snapshots', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->date('snap_date');
            $t->unsignedInteger('staff_users')->default(0);
            $t->unsignedInteger('active_customers')->default(0);
            $t->unsignedInteger('total_customers')->default(0);
            $t->unsignedInteger('sms_sent')->default(0);
            $t->unsignedInteger('routers')->default(0);
            $t->dateTime('created_at')->nullable();
            $t->unique(['tenant_id', 'snap_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saas_usage_snapshots');
        Schema::dropIfExists('saas_subscriptions');
        Schema::dropIfExists('saas_plans');
    }
};
