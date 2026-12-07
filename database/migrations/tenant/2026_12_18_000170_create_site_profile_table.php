<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The ISP's own public web page: one row. The text is theirs; packages and prices come from `packages`.
        Schema::connection('tenant')->create('site_profile', function (Blueprint $t): void {
            $t->unsignedTinyInteger('id')->primary();
            $t->json('content');
            $t->string('logo_path', 120)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->dateTime('updated_at');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('site_profile');
    }
};
