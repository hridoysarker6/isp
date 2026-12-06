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
        // One row per online payment provider this ISP uses. The ISP's own merchant account: the money goes
        // straight to them, and every secret is encrypted with the ISP's own key (docs/11 §৪ model 1).
        Schema::connection('tenant')->create('gateway_accounts', function (Blueprint $t): void {
            $t->id();
            $t->string('provider', 20)->unique(); // bkash | nagad | sslcommerz
            $t->string('mode', 8)->default('sandbox'); // sandbox | live
            $t->boolean('is_enabled')->default(false);
            $t->text('credentials_encrypted')->nullable();
            $t->text('webhook_token_encrypted')->nullable();
            $t->unsignedBigInteger('money_account_id')->nullable(); // where this provider settles to
            $t->dateTime('last_checked_at')->nullable();
            $t->boolean('last_check_ok')->nullable();
            $t->string('last_check_message', 200)->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('gateway_accounts');
    }
};
