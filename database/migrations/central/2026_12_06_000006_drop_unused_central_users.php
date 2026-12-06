<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    /** Databases created before the cleanup still carry the starter kit's tables; nothing uses them. */
    public function up(): void
    {
        Schema::connection('central')->dropIfExists('password_reset_tokens');
        Schema::connection('central')->dropIfExists('users');
    }

    public function down(): void
    {
        // intentionally empty: these tables were never part of the design
    }
};
