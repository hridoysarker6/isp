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
        $s = Schema::connection('tenant');

        $s->create('employees', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 120);
            $t->string('phone', 20)->nullable();
            $t->string('designation', 80)->nullable();
            $t->unsignedBigInteger('user_id')->nullable(); // set when the person also logs in (technician, collector, staff)
            $t->bigInteger('base_minor')->default(0);
            $t->bigInteger('allowance_minor')->default(0);
            $t->bigInteger('deduction_minor')->default(0);
            $t->date('joined_on');
            $t->date('left_on')->nullable();
            $t->string('status', 8)->default('active'); // active | left
            $t->dateTime('created_at');
            $t->index('status');
        });

        // Money lent to an employee: an asset until it is taken back out of salary.
        $s->create('employee_advances', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('employee_id');
            $t->bigInteger('amount_minor');
            $t->bigInteger('recovered_minor')->default(0);
            $t->bigInteger('installment_minor'); // taken from each month's salary until it is back
            $t->date('given_on');
            $t->unsignedBigInteger('money_account_id');
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('created_by');
            $t->dateTime('created_at');
            $t->foreign('employee_id')->references('id')->on('employees');
        });

        $s->create('payroll_runs', function (Blueprint $t): void {
            $t->id();
            $t->char('month', 7)->unique(); // YYYY-MM
            $t->string('status', 8); // draft | paid
            $t->bigInteger('total_net_minor')->default(0);
            $t->bigInteger('total_recovered_minor')->default(0);
            $t->unsignedBigInteger('money_account_id')->nullable();
            $t->date('paid_on')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('paid_by')->nullable();
            $t->dateTime('created_at');
        });

        $s->create('payroll_lines', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('run_id');
            $t->unsignedBigInteger('employee_id');
            $t->bigInteger('base_minor');
            $t->bigInteger('allowance_minor')->default(0);
            $t->bigInteger('bonus_minor')->default(0);
            $t->bigInteger('deduction_minor')->default(0);
            $t->bigInteger('advance_recovery_minor')->default(0);
            $t->bigInteger('net_minor');
            $t->string('note', 255)->nullable();
            $t->unique(['run_id', 'employee_id']);
            $t->foreign('run_id')->references('id')->on('payroll_runs');
            $t->foreign('employee_id')->references('id')->on('employees');
        });

        $db = DB::connection('tenant');
        $db->table('ledger_accounts')->updateOrInsert(['code' => 'SALARY_EXPENSE'], ['name' => 'Salary expense', 'type' => 'expense', 'party_type' => null, 'is_system' => true]);
        $db->table('ledger_accounts')->updateOrInsert(['code' => 'EMPLOYEE_ADVANCE'], ['name' => 'Employee advances', 'type' => 'asset', 'party_type' => null, 'is_system' => true]);
    }

    public function down(): void
    {
        $s = Schema::connection('tenant');
        $s->dropIfExists('payroll_lines');
        $s->dropIfExists('payroll_runs');
        $s->dropIfExists('employee_advances');
        $s->dropIfExists('employees');
    }
};
