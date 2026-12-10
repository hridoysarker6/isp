<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $t): void {
            $t->dateTime('suspended_at')->nullable();
            $t->string('suspended_reason', 255)->nullable();
            $t->unsignedBigInteger('suspended_by')->nullable();
            $t->string('terminated_reason', 255)->nullable();
            $t->unsignedBigInteger('terminated_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $t): void {
            $t->dropColumn(['suspended_at', 'suspended_reason', 'suspended_by', 'terminated_reason', 'terminated_by']);
        });
    }
};
