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
        Schema::connection('central')->create('router_tunnels', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->uuid('router_uuid')->unique();
            $t->string('kind', 12)->default('wireguard'); // wireguard | sstp | ovpn | public_api
            $t->string('peer_public_key', 64)->nullable();
            $t->string('tunnel_ip', 15)->unique(); // one platform-wide address plan: ISP private subnets overlap
            $t->string('allowed_ips', 60)->nullable();
            $t->string('status', 10)->default('pending'); // pending | up | down
            $t->dateTime('last_handshake_at')->nullable();
            $t->dateTime('rotated_at')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'status']);
            $t->foreign('tenant_id')->references('id')->on('tenants');
        });
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('router_tunnels');
    }
};
