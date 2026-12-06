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

        // the numbers a customer pays from (bKash, Nagad...), used later to match incoming payments
        $s->create('customer_payment_numbers', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('customer_id');
            $t->string('method', 12); // bkash | nagad | rocket | bank
            $t->string('number', 40);
            $t->string('label', 60)->nullable();
            $t->dateTime('created_at')->nullable();
            $t->unique(['customer_id', 'method', 'number']);
            $t->index(['method', 'number']);
        });

        // KYC files live on the tenant disk; only the path and facts about the file are kept here
        $s->create('customer_documents', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('customer_id')->index();
            $t->string('kind', 16); // nid_front | nid_back | photo | other
            $t->string('path', 255);
            $t->string('original_name', 190);
            $t->string('mime', 60);
            $t->unsignedInteger('size_bytes');
            $t->unsignedBigInteger('uploaded_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->dateTime('approved_at')->nullable();
            $t->dateTime('created_at')->nullable();
        });

        // monthly goals per branch (or for the whole ISP when branch_id is null)
        $s->create('business_targets', function (Blueprint $t): void {
            $t->id();
            $t->char('period', 7); // 2026-12
            $t->unsignedBigInteger('branch_id')->default(0); // 0 = whole ISP
            $t->string('metric', 20); // new_customers | collection_minor | active_customers
            $t->unsignedBigInteger('target_value');
            $t->unsignedBigInteger('set_by')->nullable();
            $t->timestamps();
            $t->unique(['period', 'branch_id', 'metric']);
        });

        // named discount rules that billing will use in Phase 4
        $s->create('discount_plans', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name', 100);
            $t->string('type', 8); // percent | fixed
            $t->unsignedBigInteger('value'); // percent (0-100) or poisha
            $t->unsignedSmallInteger('months')->nullable(); // null = until removed
            $t->boolean('needs_approval')->default(false);
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        $s = Schema::connection('tenant');
        foreach (['discount_plans', 'business_targets', 'customer_documents', 'customer_payment_numbers'] as $table) {
            $s->dropIfExists($table);
        }
    }
};
