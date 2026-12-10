<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection('tenant')->create('investments', function (Blueprint $t): void {
            $t->id();
            $t->string('asset_type', 16); // router | olt | switch | fiber | onu | power | tools | vehicle | other
            $t->string('name', 120);
            $t->unsignedInteger('quantity')->default(1);
            $t->bigInteger('amount_minor'); // total paid, not per unit
            $t->unsignedBigInteger('money_account_id');
            $t->date('purchase_date');
            $t->string('supplier', 120)->nullable();
            $t->unsignedBigInteger('zone_id')->nullable();
            $t->unsignedBigInteger('pop_id')->nullable();
            $t->unsignedBigInteger('router_id')->nullable();
            $t->string('note', 255)->nullable();
            $t->string('status', 12); // pending | approved | rejected | void
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->dateTime('approved_at')->nullable();
            $t->string('decision_note', 255)->nullable();
            $t->dateTime('created_at');
            $t->index(['status', 'purchase_date']);
            $t->index(['zone_id', 'status']);
            $t->foreign('money_account_id')->references('id')->on('money_accounts');
            $t->foreign('zone_id')->references('id')->on('zones');
            $t->foreign('pop_id')->references('id')->on('pops');
        });

        DB::connection('tenant')->table('ledger_accounts')->updateOrInsert(['code' => 'FIXED_ASSETS'], ['name' => 'Network equipment & fixed assets', 'type' => 'asset', 'party_type' => null, 'is_system' => true]);
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('investments');
    }
};
