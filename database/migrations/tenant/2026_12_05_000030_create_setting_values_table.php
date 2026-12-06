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
        Schema::connection('tenant')->create('setting_values', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 100);
            $table->string('scope_type', 20);
            $table->unsignedBigInteger('scope_id')->default(0); // 0 = tenant-wide
            $table->text('value'); // JSON; encrypted for sensitive settings
            $table->date('effective_from');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->unique(['key', 'scope_type', 'scope_id', 'effective_from'], 'setting_values_unique');
            $table->index(['key', 'scope_type', 'scope_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('setting_values');
    }
};
