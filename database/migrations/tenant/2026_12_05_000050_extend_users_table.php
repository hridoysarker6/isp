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
        Schema::connection('tenant')->table('users', function (Blueprint $table): void {
            $table->string('status', 12)->default('active')->after('password'); // active | disabled
            $table->boolean('must_change_password')->default(false)->after('status');
            $table->rememberToken()->after('must_change_password');
            $table->dateTime('last_login_at')->nullable()->after('remember_token');
            $table->dateTime('last_active_at')->nullable()->after('last_login_at');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('users', function (Blueprint $table): void {
            $table->dropColumn(['status', 'must_change_password', 'remember_token', 'last_login_at', 'last_active_at']);
        });
    }
};
