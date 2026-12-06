<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 5: why a line is limited (holds), what was decided (events, runs), and the small tools around it (promise, exempt, ticket, package change). docs/12 §১১. */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $s = Schema::connection('tenant');

        $s->table('connections', function (Blueprint $t): void {
            $t->string('actual_level', 12)->nullable()->after('service_level');
            $t->dateTime('actual_level_at')->nullable()->after('actual_level');
            $t->string('sync_status', 10)->default('unknown')->after('actual_level_at'); // in_sync | pending | failed | unknown
            $t->unsignedTinyInteger('suspend_stage')->default(0)->after('sync_status');
            $t->dateTime('stage_since')->nullable()->after('suspend_stage');
            $t->dateTime('level_changed_at')->nullable()->after('stage_since');
        });

        $s->create('connection_holds', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('connection_id');
            $t->string('reason_code', 24);
            $t->string('level', 12); // restricted | disabled | none (migration_hold gives no command)
            $t->string('source', 10)->default('system'); // system | user | reseller
            $t->dateTime('set_at');
            $t->unsignedBigInteger('set_by')->nullable();
            $t->dateTime('stage_since')->nullable(); // when the ladder for this hold began
            $t->dateTime('expires_at')->nullable();
            $t->dateTime('deferred_until')->nullable(); // a promise or part-payment keeps the hold but lifts its effect until then
            $t->string('note', 255)->nullable();
            $t->dateTime('cleared_at')->nullable();
            $t->unsignedBigInteger('cleared_by')->nullable();
            $t->json('meta')->nullable();
            // one active hold per reason; a cleared hold has NULL here and so never collides
            $t->string('active_reason', 24)->nullable()->virtualAs('IF(cleared_at IS NULL, reason_code, NULL)');
            $t->unique(['connection_id', 'active_reason'], 'connection_holds_active_unique');
            $t->index(['connection_id', 'cleared_at']);
            $t->index(['reason_code', 'cleared_at']);
            $t->foreign('connection_id')->references('id')->on('connections');
        });

        $s->create('connection_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('connection_id');
            $t->string('type', 24); // hold_added hold_removed level_changed command_superseded drift_detected external_change ...
            $t->string('from_level', 12)->nullable();
            $t->string('to_level', 12)->nullable();
            $t->string('reason', 255)->nullable();
            $t->string('trigger', 24)->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedInteger('state_version')->nullable();
            $t->json('meta')->nullable();
            $t->dateTime('created_at');
            $t->index(['connection_id', 'id']);
            $t->foreign('connection_id')->references('id')->on('connections');
        });

        $s->create('promises', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('connection_id');
            $t->unsignedBigInteger('customer_id');
            $t->date('promised_until');
            $t->unsignedBigInteger('amount_minor')->default(0);
            $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('created_by');
            $t->string('status', 10)->default('active'); // active | kept | broken | cancelled
            $t->dateTime('created_at');
            $t->dateTime('closed_at')->nullable();
            $t->index(['connection_id', 'status']);
            $t->index(['customer_id', 'created_at']);
            $t->foreign('connection_id')->references('id')->on('connections');
        });

        $s->create('suspension_exemptions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('connection_id');
            $t->string('mode', 12)->default('skip'); // skip | notify_only
            $t->string('reason', 255);
            $t->date('expires_on'); // always bounded
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('revoked_at')->nullable();
            $t->unsignedBigInteger('revoked_by')->nullable();
            $t->index(['connection_id', 'revoked_at']);
            $t->foreign('connection_id')->references('id')->on('connections');
        });

        $s->create('suspension_runs', function (Blueprint $t): void {
            $t->id();
            $t->string('run_key', 80)->unique(); // kind:date, so a second run the same day is a no-op
            $t->string('kind', 10); // due | expiry
            $t->string('status', 20)->default('running'); // running completed held_for_approval approved canceled
            $t->unsignedInteger('candidates')->default(0);
            $t->unsignedInteger('executed')->default(0);
            $t->json('skipped_by_guard')->nullable();
            $t->json('preview')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->dateTime('started_at');
            $t->dateTime('finished_at')->nullable();
        });

        $s->create('scheduled_package_changes', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('connection_id');
            $t->unsignedBigInteger('from_package_id');
            $t->unsignedBigInteger('to_package_id');
            $t->date('effective_on');
            $t->string('status', 10)->default('scheduled'); // scheduled | applied | cancelled
            $t->unsignedBigInteger('priced_invoice_id')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->dateTime('created_at');
            $t->dateTime('applied_at')->nullable();
            $t->index(['status', 'effective_on']);
            $t->foreign('connection_id')->references('id')->on('connections');
        });

        $s->create('tickets', function (Blueprint $t): void {
            $t->id();
            $t->string('ticket_no', 20)->unique();
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('connection_id')->nullable();
            $t->string('subject', 160);
            $t->text('body')->nullable();
            $t->string('category', 16)->default('general'); // general | no_internet | slow | billing | other
            $t->string('priority', 8)->default('normal'); // low | normal | high
            $t->string('status', 10)->default('open'); // open | assigned | closed
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('source', 10)->default('staff'); // staff | customer | system
            $t->dateTime('created_at');
            $t->dateTime('closed_at')->nullable();
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->index(['status', 'created_at']);
            $t->index('customer_id');
            $t->foreign('customer_id')->references('id')->on('customers');
        });

        $s->create('ticket_comments', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('ticket_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->text('body');
            $t->dateTime('created_at');
            $t->index('ticket_id');
            $t->foreign('ticket_id')->references('id')->on('tickets');
        });
    }

    public function down(): void
    {
        $s = Schema::connection('tenant');
        foreach (['ticket_comments', 'tickets', 'scheduled_package_changes', 'suspension_runs', 'suspension_exemptions', 'promises', 'connection_events', 'connection_holds'] as $table) {
            $s->dropIfExists($table);
        }
        $s->table('connections', function (Blueprint $t): void {
            $t->dropColumn(['actual_level', 'actual_level_at', 'sync_status', 'suspend_stage', 'stage_since', 'level_changed_at']);
        });
    }
};
