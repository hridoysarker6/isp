<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    private const CATEGORIES = [
        ['bandwidth', 'Bandwidth / upstream', 1], ['electricity', 'Electricity', 2], ['rent', 'Office & POP rent', 3], ['salary', 'Salary', 4],
        ['repair', 'Repair & maintenance', 5], ['transport', 'Transport & fuel', 6], ['office', 'Office supplies', 7], ['marketing', 'Marketing', 8], ['other', 'Other', 99],
    ];

    public function up(): void
    {
        $s = Schema::connection('tenant');

        $s->create('expense_categories', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 32)->unique();
            $t->string('name', 80);
            $t->unsignedSmallInteger('sort')->default(50);
            $t->boolean('is_active')->default(true);
        });

        $s->create('expenses', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('category_id');
            $t->bigInteger('amount_minor');
            $t->unsignedBigInteger('money_account_id');
            $t->date('expense_date');
            $t->string('vendor', 120)->nullable();
            $t->string('note', 255)->nullable();
            $t->string('receipt_path', 190)->nullable();
            $t->string('receipt_name', 190)->nullable();
            $t->string('status', 12); // pending | approved | rejected | void
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->dateTime('approved_at')->nullable();
            $t->string('decision_note', 255)->nullable();
            $t->dateTime('created_at');
            $t->index(['status', 'expense_date']);
            $t->index(['category_id', 'expense_date']);
            $t->foreign('category_id')->references('id')->on('expense_categories');
            $t->foreign('money_account_id')->references('id')->on('money_accounts');
        });

        $db = DB::connection('tenant');
        foreach (self::CATEGORIES as [$code, $name, $sort]) {
            $db->table('expense_categories')->insert(['code' => $code, 'name' => $name, 'sort' => $sort, 'is_active' => true]);
        }
        // Existing ISPs need the cost account the postings debit.
        $db->table('ledger_accounts')->updateOrInsert(['code' => 'OPERATING_EXPENSE'], ['name' => 'Operating expense', 'type' => 'expense', 'party_type' => null, 'is_system' => true]);
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('expenses');
        Schema::connection('tenant')->dropIfExists('expense_categories');
    }
};
