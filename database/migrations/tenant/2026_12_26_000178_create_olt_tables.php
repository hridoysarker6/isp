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
        Schema::connection('tenant')->create('olts', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 80)->unique();
            $t->string('vendor', 40)->nullable(); // a label only; the OIDs below decide what is read
            $t->string('host', 64);
            $t->unsignedSmallInteger('port')->default(161);
            $t->text('community_encrypted'); // SNMP v2c read community, encrypted per ISP, never shown again
            $t->unsignedBigInteger('pop_id')->nullable();
            // Where this OLT keeps one value per ONU. Vendors differ, so the ISP (or us, from the vendor MIB) fills these in.
            $t->string('oid_serial', 120);
            $t->string('oid_status', 120);
            $t->string('oid_rx', 120);
            $t->string('oid_name', 120)->nullable();
            $t->integer('online_value')->default(1); // the status number that means "ONU is up"
            $t->unsignedInteger('rx_divisor')->default(100); // raw value ÷ this = dBm (many OLTs report hundredths)
            $t->integer('weak_centi_dbm')->default(-2700); // at or below this is a weak signal
            $t->boolean('is_active')->default(true);
            $t->string('status', 8)->default('unknown'); // unknown | up | down
            $t->dateTime('last_polled_at')->nullable();
            $t->string('last_error', 160)->nullable();
            $t->dateTime('created_at');
            $t->dateTime('updated_at');
            $t->foreign('pop_id')->references('id')->on('pops');
        });

        Schema::connection('tenant')->create('onus', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('olt_id');
            $t->string('index_key', 64); // what follows the base OID: identifies the ONU on that OLT
            $t->string('serial', 64);
            $t->string('label', 120)->nullable();
            $t->string('status', 8); // online | offline
            $t->integer('rx_centi_dbm')->nullable(); // −21.40 dBm is stored as −2140
            $t->string('signal', 6)->default('none'); // ok | weak | none
            $t->dateTime('last_seen_at')->nullable();
            $t->dateTime('offline_since')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('updated_at');
            $t->unique(['olt_id', 'index_key']);
            $t->index('serial');
            $t->index(['status', 'signal']);
            $t->foreign('olt_id')->references('id')->on('olts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('onus');
        Schema::connection('tenant')->dropIfExists('olts');
    }
};
