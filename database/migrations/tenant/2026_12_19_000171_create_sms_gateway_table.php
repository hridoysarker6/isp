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
        // The ISP's own account at an SMS provider (one row). The whole config is encrypted: it carries the API key.
        Schema::connection('tenant')->create('sms_gateway', function (Blueprint $t): void {
            $t->unsignedTinyInteger('id')->primary();
            $t->text('config_encrypted');
            $t->dateTime('last_test_at')->nullable();
            $t->boolean('last_test_ok')->nullable();
            $t->string('last_test_message', 250)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->dateTime('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('sms_gateway');
    }
};
