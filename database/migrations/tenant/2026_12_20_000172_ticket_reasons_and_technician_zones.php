<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $s = Schema::connection('tenant');

        // The ISP's own list of "why did the line fail" reasons; the owner may add or hide entries.
        $s->create('ticket_reasons', function (Blueprint $t): void {
            $t->string('code', 24)->primary();
            $t->string('name', 80);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
        });
        foreach ([
            ['fiber_cut', 'ফাইবার কাটা', 10], ['onu_router', 'ONU / রাউটার', 20], ['power', 'বিদ্যুৎ', 30],
            ['slow', 'স্লো স্পিড', 40], ['billing', 'বিল', 50], ['other', 'অন্যান্য', 90],
        ] as [$code, $name, $sort]) {
            DB::connection('tenant')->table('ticket_reasons')->insert(['code' => $code, 'name' => $name, 'sort' => $sort, 'is_active' => true]);
        }

        $s->table('tickets', function (Blueprint $t): void {
            $t->string('reason_code', 24)->nullable()->after('category');
            $t->unsignedBigInteger('zone_id')->nullable()->after('connection_id');
            $t->dateTime('assigned_at')->nullable()->after('assigned_to');
            $t->dateTime('started_at')->nullable()->after('assigned_at');
            $t->index(['assigned_to', 'status']);
            $t->index('zone_id');
        });
        DB::connection('tenant')->table('tickets')->where('category', 'slow')->update(['reason_code' => 'slow']);
        DB::connection('tenant')->table('tickets')->where('category', 'billing')->update(['reason_code' => 'billing']);
        DB::connection('tenant')->table('tickets')->whereNull('reason_code')->update(['reason_code' => 'other']);
        // Existing tickets take the zone of their customer.
        DB::connection('tenant')->statement('UPDATE tickets t JOIN customers c ON c.id = t.customer_id SET t.zone_id = c.zone_id WHERE t.zone_id IS NULL');

        $s->create('technician_zones', function (Blueprint $t): void {
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('zone_id');
            $t->primary(['user_id', 'zone_id']);
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->foreign('zone_id')->references('id')->on('zones')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        $s = Schema::connection('tenant');
        $s->dropIfExists('technician_zones');
        $s->table('tickets', function (Blueprint $t): void {
            $t->dropIndex(['assigned_to', 'status']);
            $t->dropIndex(['zone_id']);
            $t->dropColumn(['reason_code', 'zone_id', 'assigned_at', 'started_at']);
        });
        $s->dropIfExists('ticket_reasons');
    }
};
