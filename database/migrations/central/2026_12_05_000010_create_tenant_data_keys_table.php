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
        Schema::create('tenant_data_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->text('key_wrapped');
            $table->string('master_key_id', 40);
            $table->string('status', 10)->default('active');
            $table->dateTime('created_at');
            $table->dateTime('retired_at')->nullable();
            $table->unique(['tenant_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_data_keys');
    }
};
