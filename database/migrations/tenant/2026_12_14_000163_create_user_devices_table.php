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
        // A phone a field user signs in from (docs/13 §১২). The secret lives only in the phone's cookie; here is its hash.
        Schema::create('user_devices', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->char('token_hash', 64)->unique();
            $t->string('label', 80);
            $t->string('user_agent', 255)->nullable();
            $t->string('status', 10)->default('pending'); // pending | approved | revoked
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->dateTime('last_seen_at')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_devices');
    }
};
