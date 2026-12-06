<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        // Our own staff (docs/13 §১১). Kept apart from every ISP's staff table.
        Schema::create('platform_users', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 120);
            $t->string('email', 190)->unique();
            $t->string('password');
            $t->string('role', 20); // owner | support | billing | devops
            $t->string('status', 12)->default('active');
            $t->rememberToken();
            $t->dateTime('last_login_at')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });

        Schema::create('platform_audit_logs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('platform_user_id')->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->string('action', 100);
            $t->string('result', 8);
            $t->string('ip', 45)->nullable();
            $t->json('meta')->nullable();
            $t->dateTime('created_at');
            $t->index(['tenant_id', 'created_at']);
        });

        Schema::create('impersonation_logs', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('platform_user_id')->constrained('platform_users');
            $t->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('reason', 255);
            $t->string('ticket_ref', 60)->nullable();
            $t->boolean('owner_consent')->default(false);
            $t->char('token_hash', 64)->unique();
            $t->dateTime('token_expires_at');
            $t->dateTime('token_used_at')->nullable();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('expires_at');
            $t->dateTime('ended_at')->nullable();
            $t->string('ip', 45)->nullable();
            $t->dateTime('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('impersonation_logs');
        Schema::dropIfExists('platform_audit_logs');
        Schema::dropIfExists('platform_users');
    }
};
