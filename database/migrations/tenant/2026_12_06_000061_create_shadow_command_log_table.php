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
        Schema::connection('tenant')->create('shadow_command_log', function (Blueprint $t): void {
            $t->id();
            $t->string('channel', 20); // sms | gateway | router | webhook
            $t->string('action', 80);
            $t->json('payload')->nullable();
            $t->string('correlation_id', 64)->nullable();
            $t->dateTime('created_at');
            $t->index(['channel', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('shadow_command_log');
    }
};
