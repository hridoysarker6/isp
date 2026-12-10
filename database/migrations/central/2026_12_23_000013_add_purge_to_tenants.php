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
            $t->dateTime('purged_at')->nullable();
            $t->unsignedBigInteger('purged_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $t): void {
            $t->dropColumn(['purged_at', 'purged_by']);
        });
    }
};
