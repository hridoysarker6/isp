<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the ISP lets a reseller do on its own customers (docs/13 §৯). Both start off: the ISP turns each on by hand. */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection('tenant')->table('resellers', function (Blueprint $t): void {
            $t->boolean('can_create_customer')->default(false)->after('low_balance_minor');
            $t->boolean('can_suspend')->default(false)->after('can_create_customer');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('resellers', function (Blueprint $t): void {
            $t->dropColumn(['can_create_customer', 'can_suspend']);
        });
    }
};
