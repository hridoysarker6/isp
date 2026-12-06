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
        // Everything a provider sends us is written down first, exactly as it came, before anything acts on it.
        // The same event twice is one row (provider + event_id), so a repeat does nothing (docs/11 §৬).
        Schema::connection('central')->create('gateway_webhook_inbox', function (Blueprint $t): void {
            $t->id();
            $t->string('provider', 20);
            $t->string('event_id', 120);
            $t->unsignedBigInteger('tenant_id')->nullable()->index();
            $t->mediumText('payload');
            $t->string('status', 12)->default('received'); // received | processed | failed | ignored
            $t->string('error', 200)->nullable();
            $t->dateTime('created_at');
            $t->dateTime('processed_at')->nullable();
            $t->unique(['provider', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('gateway_webhook_inbox');
    }
};
