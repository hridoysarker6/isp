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
        // A provider calls one address for every ISP. The secret part of that address says which ISP it is for.
        // Only a hash is kept here; the ISP's own database keeps the token itself, encrypted, so it can show the address.
        Schema::connection('central')->create('gateway_webhook_routes', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('provider', 20);
            $t->char('token_hash', 64)->unique();
            $t->dateTime('created_at')->nullable();
            $t->unique(['tenant_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('gateway_webhook_routes');
    }
};
