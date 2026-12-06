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
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name', 150);
            $table->string('slug', 60)->unique();
            $table->string('status', 20)->default('provisioning');
            $table->string('db_host', 150);
            $table->unsignedSmallInteger('db_port')->default(3306);
            $table->string('db_name', 64);
            $table->text('db_user');
            $table->text('db_password');
            $table->unsignedInteger('active_data_key_version')->default(1);
            $table->string('operating_mode', 20)->default('shadow');
            $table->string('owner_name', 150)->nullable();
            $table->string('owner_phone', 30)->nullable();
            $table->string('owner_email', 150)->nullable();
            $table->string('locale', 10)->default('bn');
            $table->string('timezone', 40)->default('Asia/Dhaka');
            $table->json('settings')->nullable();
            $table->dateTime('trial_ends_at')->nullable();
            $table->dateTime('activated_at')->nullable();
            $table->dateTime('terminated_at')->nullable();
            $table->string('schema_version', 30)->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });

        Schema::create('tenant_domains', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('domain', 190)->unique();
            $table->string('type', 20)->default('subdomain');
            $table->dateTime('verified_at')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_domains');
        Schema::dropIfExists('tenants');
    }
};
