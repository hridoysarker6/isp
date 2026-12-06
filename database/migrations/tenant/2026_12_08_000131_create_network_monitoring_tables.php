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

        // Compliance record: who had which IP when. Never deleted by a tenant (docs/08).
        $s->create('session_history', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('connection_id')->nullable();
            $t->unsignedBigInteger('router_id');
            $t->string('session_id', 60);
            $t->string('username', 60)->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('mac', 17)->nullable();
            $t->dateTime('started_at');
            $t->dateTime('ended_at')->nullable();
            $t->string('terminate_cause', 40)->nullable();
            $t->unsignedBigInteger('bytes_in')->default(0);
            $t->unsignedBigInteger('bytes_out')->default(0);
            $t->index(['ip', 'started_at']);
            $t->index(['connection_id', 'started_at']);
            $t->index(['router_id', 'session_id']);
        });

        $s->create('usage_daily', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('connection_id');
            $t->date('usage_date');
            $t->unsignedBigInteger('bytes_in')->default(0);
            $t->unsignedBigInteger('bytes_out')->default(0);
            $t->unsignedInteger('sessions')->default(0);
            $t->unsignedInteger('online_seconds')->default(0);
            $t->unique(['connection_id', 'usage_date']);
        });

        $s->create('cgnat_mappings', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('router_id');
            $t->string('private_ip', 45); // one address, or a CIDR such as 100.64.1.0/28
            $t->string('public_ip', 45);
            $t->unsignedSmallInteger('port_start');
            $t->unsignedSmallInteger('port_end');
            $t->dateTime('effective_from');
            $t->dateTime('effective_to')->nullable(); // history is closed, never deleted
            $t->index(['public_ip', 'port_start', 'port_end']);
            $t->foreign('router_id')->references('id')->on('routers');
        });

        $s->create('compliance_lookups', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->json('query');
            $t->string('reason', 255);
            $t->json('result_connection_ids');
            $t->dateTime('created_at');
        });

        $s->create('reconcile_findings', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('router_id');
            $t->unsignedBigInteger('connection_id')->nullable();
            $t->string('kind', 20); // drift | external_change | unknown_secret | unknown_session | missing_secret
            $t->json('desired')->nullable();
            $t->json('actual')->nullable();
            $t->string('action', 10); // reverted | adopted | alerted
            $t->dateTime('detected_at');
            $t->dateTime('resolved_at')->nullable();
            $t->index(['router_id', 'resolved_at']);
            $t->foreign('router_id')->references('id')->on('routers');
        });

        $s->create('router_snapshots', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('router_id');
            $t->string('kind', 12); // pre_cutover | manual
            $t->longText('content'); // JSON: ppp profiles, pools and secrets as the router had them
            $t->unsignedInteger('secret_count')->default(0);
            $t->unsignedBigInteger('taken_by')->nullable();
            $t->dateTime('taken_at');
            $t->index('router_id');
            $t->foreign('router_id')->references('id')->on('routers');
        });
    }

    public function down(): void
    {
        foreach (['router_snapshots', 'reconcile_findings', 'compliance_lookups', 'cgnat_mappings', 'usage_daily', 'session_history'] as $t) {
            Schema::connection('tenant')->dropIfExists($t);
        }
    }
};
