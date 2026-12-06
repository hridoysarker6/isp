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
        // Agent resellers on the prepaid wallet model (docs/10 §১১, §২০.৬). One level for now; `path` is there for sub-resellers later.
        Schema::create('resellers', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name', 120);
            $t->string('kind', 10)->default('agent'); // agent | licensed (licensed is a separate tenant, not handled here)
            $t->string('mode', 20)->default('reseller_wallet');
            $t->string('status', 12)->default('active'); // active | suspended
            $t->string('phone', 30)->nullable();
            $t->string('email', 190)->nullable();
            $t->string('address', 255)->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('path', 120)->default('/');
            $t->unsignedBigInteger('credit_limit_minor')->default(0); // how far below zero the wallet may go
            $t->unsignedBigInteger('low_balance_minor')->default(0); // warn when the wallet falls under this
            $t->text('note')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });

        Schema::create('reseller_package_rates', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('reseller_id');
            $t->unsignedBigInteger('package_id');
            $t->unsignedBigInteger('wholesale_price_minor');
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
            $t->unique(['reseller_id', 'package_id']);
        });

        // A reseller pays the ISP first; staff record it, a second person approves (maker-checker), then the wallet is credited.
        Schema::create('reseller_topups', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('reseller_id')->index();
            $t->unsignedBigInteger('amount_minor');
            $t->string('method', 12);
            $t->string('trx_id', 60)->nullable();
            $t->string('trx_key', 80)->nullable()->unique(); // method:trx_id, so one bKash transaction credits once
            $t->unsignedBigInteger('money_account_id');
            $t->string('status', 10)->default('pending'); // pending | approved | rejected
            $t->unsignedBigInteger('requested_by');
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->string('note', 255)->nullable();
            $t->dateTime('created_at')->nullable();
        });

        Schema::table('recharges', function (Blueprint $t): void {
            $t->unsignedBigInteger('reseller_id')->nullable()->after('customer_id'); // set when a reseller paid wholesale from their wallet
            $t->unsignedBigInteger('retail_minor')->nullable()->after('total_minor'); // what the customer is told it costs
        });
    }

    public function down(): void
    {
        Schema::table('recharges', function (Blueprint $t): void {
            $t->dropColumn(['reseller_id', 'retail_minor']);
        });
        Schema::dropIfExists('reseller_topups');
        Schema::dropIfExists('reseller_package_rates');
        Schema::dropIfExists('resellers');
    }
};
