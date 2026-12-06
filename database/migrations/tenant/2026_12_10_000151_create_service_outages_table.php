<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An open area-wide problem. While one is open, nobody in that area is cut for unpaid bills (docs/12 §৬.৫). */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection('tenant')->create('service_outages', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('pop_id')->nullable(); // null = the whole network
            $t->string('title', 160);
            $t->dateTime('started_at');
            $t->dateTime('ended_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->index(['ended_at', 'pop_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('service_outages');
    }
};
