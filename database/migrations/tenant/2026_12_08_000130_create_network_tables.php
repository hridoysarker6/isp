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

        $s->create('routers', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 80)->unique();
            $t->string('type', 12)->default('mikrotik'); // mikrotik | bdcom | huawei | radius
            $t->string('host', 120);
            $t->unsignedSmallInteger('port')->default(8729);
            $t->boolean('use_ssl')->default(true);
            $t->text('api_user_encrypted')->nullable();
            $t->text('api_password_encrypted')->nullable();
            $t->string('connectivity', 12)->default('vpn'); // vpn | public_api
            $t->uuid('tunnel_uuid')->nullable();
            $t->unsignedBigInteger('pop_id')->nullable();
            $t->string('status', 10)->default('unknown'); // up | down | unknown
            $t->dateTime('last_seen_at')->nullable();
            $t->string('ros_version', 30)->nullable();
            $t->string('write_owner', 10)->default('legacy'); // legacy until cutover: we never write to a legacy router
            $t->string('mode', 10)->default('shadow'); // normal | shadow
            // circuit breaker, per router
            $t->unsignedSmallInteger('failure_streak')->default(0);
            $t->dateTime('breaker_open_until')->nullable();
            $t->string('notes', 255)->nullable();
            $t->timestamps();
            $t->foreign('pop_id')->references('id')->on('pops');
        });

        $s->create('router_profiles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('router_id');
            $t->string('name', 80);
            $t->unsignedBigInteger('package_id')->nullable();
            $t->string('rate_limit', 40)->nullable();
            $t->string('address_pool', 60)->nullable();
            $t->boolean('restricted')->default(false); // walled garden
            $t->dateTime('synced_at')->nullable();
            $t->unique(['router_id', 'name']);
            $t->foreign('router_id')->references('id')->on('routers');
        });

        $s->create('ip_pools', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('router_id');
            $t->string('name', 60);
            $t->string('range', 120);
            $t->string('gateway', 45)->nullable();
            $t->string('type', 12)->default('dynamic'); // dynamic | static | restricted
            $t->unique(['router_id', 'name']);
            $t->foreign('router_id')->references('id')->on('routers');
        });

        $s->create('network_commands', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('router_id');
            $t->unsignedBigInteger('connection_id')->nullable();
            $t->string('command', 40);
            $t->json('payload');
            $t->string('command_key', 120)->unique(); // version-based, never date-based (docs/08)
            $t->string('status', 16)->default('pending'); // pending running succeeded failed dead superseded skipped_shadow
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->dateTime('next_attempt_at')->nullable();
            $t->string('last_error', 500)->nullable();
            $t->string('requested_by', 8)->default('system'); // system | user
            $t->unsignedBigInteger('requested_by_user')->nullable();
            $t->string('correlation_id', 64)->nullable();
            $t->unsignedInteger('state_version')->nullable();
            $t->string('target_level', 12)->nullable();
            $t->unsignedInteger('sequence_no')->default(0);
            $t->unsignedTinyInteger('priority')->default(5);
            $t->dateTime('superseded_at')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('finished_at')->nullable();
            $t->index(['status', 'next_attempt_at']);
            $t->index(['router_id', 'status']);
            $t->foreign('router_id')->references('id')->on('routers');
        });

        $s->create('network_command_attempts', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('command_id');
            $t->dateTime('started_at');
            $t->dateTime('finished_at')->nullable();
            $t->string('outcome', 12); // ok | failed | skipped
            $t->string('error', 500)->nullable();
            $t->string('router_response', 500)->nullable();
            $t->index('command_id');
            $t->foreign('command_id')->references('id')->on('network_commands');
        });

        $s->create('online_sessions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('connection_id')->nullable();
            $t->unsignedBigInteger('router_id');
            $t->string('session_id', 60);
            $t->string('username', 60)->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('caller_mac', 17)->nullable();
            $t->unsignedInteger('uptime_sec')->default(0);
            $t->dateTime('started_at')->nullable();
            $t->dateTime('last_seen_at');
            $t->unique(['router_id', 'session_id']);
            $t->index('connection_id');
            $t->foreign('router_id')->references('id')->on('routers');
        });

        $s->table('connections', function (Blueprint $t): void {
            $t->foreign('router_id')->references('id')->on('routers');
        });
    }

    public function down(): void
    {
        $s = Schema::connection('tenant');
        $s->table('connections', fn (Blueprint $t) => $t->dropForeign(['router_id']));
        foreach (['online_sessions', 'network_command_attempts', 'network_commands', 'ip_pools', 'router_profiles', 'routers'] as $table) {
            $s->dropIfExists($table);
        }
    }
};
