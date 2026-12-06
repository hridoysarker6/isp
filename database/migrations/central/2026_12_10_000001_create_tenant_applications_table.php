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
        // An ISP asks to join; nothing is created for it (no database, no domain) until our staff approves.
        Schema::create('tenant_applications', function (Blueprint $t): void {
            $t->id();
            $t->char('uuid', 36)->unique();
            $t->string('isp_name', 120);
            $t->string('slug', 40)->index();
            $t->string('owner_name', 120);
            $t->string('owner_phone', 30);
            $t->string('owner_email', 190)->index();
            $t->string('password_hash'); // already hashed; becomes the owner's password on approval
            // pending_email → pending_review → approved (provisioning) → active | failed ; or rejected
            $t->string('status', 20)->default('pending_email')->index();
            $t->char('email_token_hash', 64)->nullable()->unique();
            $t->dateTime('email_verified_at')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->dateTime('reviewed_at')->nullable();
            $t->string('reject_reason', 255)->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable()->index();
            $t->string('ip', 45)->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_applications');
    }
};
