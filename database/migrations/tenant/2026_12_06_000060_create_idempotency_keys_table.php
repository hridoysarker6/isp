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
        Schema::connection('tenant')->create('idempotency_keys', function (Blueprint $t): void {
            $t->id();
            $t->char('scope_key', 64)->unique(); // sha256(user | method | route | client key)
            $t->char('request_hash', 64);
            $t->string('status', 12); // in_progress | completed
            $t->unsignedSmallInteger('response_status')->nullable();
            $t->string('response_type', 100)->nullable();
            $t->longText('response_body')->nullable();
            $t->dateTime('expires_at');
            $t->dateTime('created_at');
            $t->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('idempotency_keys');
    }
};
