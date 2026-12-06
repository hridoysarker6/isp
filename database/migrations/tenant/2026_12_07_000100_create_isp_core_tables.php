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

        $s->create('branches', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name', 100);
            $t->string('address', 255)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        $s->create('zones', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('branch_id');
            $t->string('code', 20)->unique();
            $t->string('name', 100);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->foreign('branch_id')->references('id')->on('branches');
        });
        $s->create('pops', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('zone_id');
            $t->string('name', 100);
            $t->decimal('lat', 9, 6)->nullable();
            $t->decimal('lng', 9, 6)->nullable();
            $t->string('address', 255)->nullable();
            $t->text('notes')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->foreign('zone_id')->references('id')->on('zones');
        });

        // Gap-free-per-name counters; the row is locked while a number is taken.
        $s->create('number_sequences', function (Blueprint $t): void {
            $t->string('name', 30)->primary(); // customer | invoice | receipt
            $t->string('prefix', 20)->default('');
            $t->unsignedBigInteger('next_value')->default(1);
            $t->unsignedTinyInteger('pad')->default(6);
            $t->string('reset_policy', 10)->default('never'); // never | yearly | monthly
            $t->string('period_key', 8)->nullable();
            $t->timestamps();
        });

        $s->create('packages', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name', 100);
            $t->string('type', 12)->default('pppoe'); // pppoe | hotspot | static | corporate
            $t->unsignedInteger('speed_down_kbps');
            $t->unsignedInteger('speed_up_kbps');
            $t->unsignedBigInteger('price_minor'); // current price, mirrors the open package_prices row
            $t->unsignedSmallInteger('validity_days')->nullable();
            $t->string('billing_type_default', 20)->nullable();
            $t->boolean('vat_applicable')->default(false);
            $t->string('router_profile_hint', 60)->nullable();
            $t->json('fup')->nullable();
            $t->json('night_schedule')->nullable();
            $t->unsignedInteger('bdix_speed_kbps')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        // Price history: an old invoice keeps the price it was issued at.
        $s->create('package_prices', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('package_id');
            $t->unsignedBigInteger('price_minor');
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['package_id', 'effective_from']);
            $t->foreign('package_id')->references('id')->on('packages');
        });

        $s->create('customers', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->string('code', 30)->unique();
            $t->string('name', 120);
            $t->string('father_name', 120)->nullable();
            $t->string('phone', 15)->index();
            $t->string('phone_alt', 15)->nullable();
            $t->string('email', 190)->nullable();
            $t->text('nid_no_encrypted')->nullable();
            $t->date('dob')->nullable();
            $t->string('gender', 10)->nullable();
            $t->string('customer_type', 12)->default('individual'); // individual | corporate
            $t->string('vat_bin', 20)->nullable();
            $t->string('address', 255)->nullable();
            $t->string('area', 100)->nullable();
            $t->decimal('lat', 9, 6)->nullable();
            $t->decimal('lng', 9, 6)->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('zone_id')->nullable();
            $t->unsignedBigInteger('pop_id')->nullable();
            $t->unsignedBigInteger('reseller_id')->nullable();
            $t->string('billing_mode', 20)->default('per_connection'); // materialized from settings at creation
            $t->string('status', 12)->default('new'); // new | active | left | blocked
            $t->date('joined_at')->nullable();
            $t->date('left_at')->nullable();
            $t->unsignedBigInteger('referred_by')->nullable();
            $t->json('tags')->nullable();
            $t->text('notes')->nullable();
            $t->json('legacy_meta')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['status', 'pop_id']);
            $t->index(['reseller_id', 'status']);
            $t->index('name');
            $t->foreign('branch_id')->references('id')->on('branches');
            $t->foreign('zone_id')->references('id')->on('zones');
            $t->foreign('pop_id')->references('id')->on('pops');
        });
        $s->create('customer_status_history', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('customer_id');
            $t->string('from_status', 12)->nullable();
            $t->string('to_status', 12);
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('by_user')->nullable();
            $t->dateTime('created_at');
            $t->index('customer_id');
            $t->foreign('customer_id')->references('id')->on('customers');
        });

        $s->create('connections', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->unsignedBigInteger('customer_id');
            $t->string('type', 12)->default('pppoe');
            $t->unsignedBigInteger('package_id');
            $t->unsignedBigInteger('router_id')->nullable(); // routers arrive in Phase 3
            $t->unsignedBigInteger('pop_id')->nullable();
            $t->string('pppoe_username', 60)->nullable();
            $t->string('username_scope', 20)->default(''); // '' normally; router id only for legacy duplicates
            $t->text('pppoe_password_encrypted')->nullable();
            $t->string('static_ip', 45)->nullable();
            $t->string('mac_address', 17)->nullable();
            $t->string('billing_type', 20); // materialized, the column is the truth
            $t->string('billing_cycle', 20);
            $t->unsignedTinyInteger('billing_day')->nullable();
            $t->date('next_bill_date')->nullable();
            $t->date('paid_until')->nullable();
            $t->date('expires_on')->nullable();
            $t->string('status', 12)->default('pending'); // pending | active | paused | terminated
            $t->string('service_level', 12)->default('full'); // computed from holds in Phase 5
            $t->unsignedBigInteger('state_version')->default(0);
            $t->dateTime('activated_at')->nullable();
            $t->dateTime('terminated_at')->nullable();
            $t->unsignedBigInteger('installation_fee_minor')->default(0);
            $t->timestamps();
            $t->unique(['username_scope', 'pppoe_username']);
            $t->index('customer_id');
            $t->index(['next_bill_date', 'status']);
            $t->index(['billing_type', 'expires_on', 'status']);
            $t->foreign('customer_id')->references('id')->on('customers');
            $t->foreign('package_id')->references('id')->on('packages');
            $t->foreign('pop_id')->references('id')->on('pops');
        });
    }

    public function down(): void
    {
        $s = Schema::connection('tenant');
        foreach (['connections', 'customer_status_history', 'customers', 'package_prices', 'packages', 'number_sequences', 'pops', 'zones', 'branches'] as $table) {
            $s->dropIfExists($table);
        }
    }
};
