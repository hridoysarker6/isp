<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * People sign in with their mobile number; many have no email. The phone column is nullable only for
 * logins made before this change, which keep working with their email until a number is added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('users', function (Blueprint $table): void {
            $table->string('phone', 11)->nullable()->unique()->after('email'); // 01XXXXXXXXX
            $table->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('users', function (Blueprint $table): void {
            $table->dropUnique(['phone']);
            $table->dropColumn('phone');
        });
    }
};
