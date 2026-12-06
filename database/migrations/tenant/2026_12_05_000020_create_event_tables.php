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
        $schema = Schema::connection('tenant');

        $schema->create('domain_events', function (Blueprint $table): void {
            $table->char('id', 26)->primary(); // ULID
            $table->string('name', 80);
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('aggregate_type', 40);
            $table->unsignedBigInteger('aggregate_id');
            $table->unsignedInteger('aggregate_seq');
            $table->string('actor_type', 20)->default('system');
            $table->string('actor_id', 40)->nullable();
            $table->char('correlation_id', 26)->nullable();
            $table->char('causation_id', 26)->nullable();
            $table->json('payload');
            $table->string('status', 15)->default('pending'); // pending|dispatched
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->dateTime('occurred_at');
            $table->dateTime('available_at');
            $table->dateTime('dispatched_at')->nullable();
            $table->unique(['aggregate_type', 'aggregate_id', 'aggregate_seq']);
            $table->index(['status', 'available_at']);
            $table->index('name');
        });

        $schema->create('processed_events', function (Blueprint $table): void {
            $table->string('consumer', 80);
            $table->char('event_id', 26);
            $table->dateTime('processed_at');
            $table->primary(['consumer', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('processed_events');
        Schema::connection('tenant')->dropIfExists('domain_events');
    }
};
