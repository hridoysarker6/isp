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
        // A reseller's own logins. They are ordinary `users` rows with no staff role at all; this table is the only thing
        // that gives them access, and only to the reseller named here (docs/13 §৯).
        Schema::create('reseller_users', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->unsignedBigInteger('reseller_id')->index();
            $t->string('role', 10)->default('owner'); // owner (RO: wallet, top-up, recharge) | staff (RS: recharge and view only)
            $t->dateTime('created_at')->nullable();
        });

        // A reseller asks for a top-up without knowing which of the ISP's accounts the money landed in; staff pick it on approval.
        Schema::table('reseller_topups', function (Blueprint $t): void {
            $t->unsignedBigInteger('money_account_id')->nullable()->change();
            $t->string('source', 10)->default('staff')->after('status'); // staff | reseller
        });
    }

    public function down(): void
    {
        Schema::table('reseller_topups', function (Blueprint $t): void {
            $t->dropColumn('source');
        });
        Schema::dropIfExists('reseller_users');
    }
};
