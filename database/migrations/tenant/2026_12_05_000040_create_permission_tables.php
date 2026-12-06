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
        $s = Schema::connection('tenant');

        $s->create('roles', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name', 80);
            $t->boolean('is_system')->default(false);
            $t->unsignedSmallInteger('rank')->default(0);
            $t->string('parent_template', 40)->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });

        $s->create('role_permissions', function (Blueprint $t): void {
            $t->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $t->string('permission', 80);
            $t->string('grade', 10);
            $t->primary(['role_id', 'permission']);
        });

        $s->create('role_limits', function (Blueprint $t): void {
            $t->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $t->string('key', 60);
            $t->unsignedBigInteger('value');
            $t->string('unit', 10)->default('count');
            $t->primary(['role_id', 'key']);
        });

        $s->create('user_roles', function (Blueprint $t): void {
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $t->dateTime('created_at')->nullable();
            $t->primary(['user_id', 'role_id']);
        });

        $s->create('user_scopes', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $t->string('scope_type', 12);
            $t->unsignedBigInteger('scope_id')->default(0);
            $t->unique(['user_id', 'role_id', 'scope_type', 'scope_id'], 'user_scopes_unique');
        });

        $s->create('approval_requests', function (Blueprint $t): void {
            $t->char('id', 26)->primary();
            $t->string('action_type', 60);
            $t->string('permission', 80);
            $t->string('subject_type', 60)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->char('payload_hash', 64);
            $t->json('payload');
            $t->bigInteger('amount_minor')->nullable();
            $t->unsignedBigInteger('requester_id');
            $t->string('status', 12)->default('pending');
            $t->string('reason', 255)->nullable();
            $t->unsignedTinyInteger('required_approvals')->default(1);
            $t->dateTime('expires_at');
            $t->dateTime('executed_at')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
            $t->index(['status', 'expires_at']);
        });

        $s->create('approval_decisions', function (Blueprint $t): void {
            $t->id();
            $t->char('approval_id', 26);
            $t->unsignedBigInteger('user_id');
            $t->string('decision', 10);
            $t->string('reason', 255);
            $t->boolean('self_approved')->default(false);
            $t->dateTime('created_at')->nullable();
            $t->unique(['approval_id', 'user_id']);
            $t->foreign('approval_id')->references('id')->on('approval_requests');
        });

        $s->create('audit_logs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('action', 100);
            $t->string('subject_type', 60)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('result', 8);
            $t->char('approval_id', 26)->nullable();
            $t->string('via', 8)->default('system');
            $t->string('reason', 255)->nullable();
            $t->string('ip', 45)->nullable();
            $t->json('meta')->nullable();
            $t->dateTime('created_at');
            $t->index(['user_id', 'created_at']);
            $t->index('action');
        });
    }

    public function down(): void
    {
        $s = Schema::connection('tenant');
        foreach (['audit_logs', 'approval_decisions', 'approval_requests', 'user_scopes', 'user_roles', 'role_limits', 'role_permissions', 'roles'] as $table) {
            $s->dropIfExists($table);
        }
    }
};
