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
        Schema::connection('tenant')->create('inventory_items', function (Blueprint $t): void {
            $t->id();
            $t->string('sku', 40)->unique();
            $t->string('name', 120);
            $t->string('category', 16); // router | onu | switch | cable | fiber | connector | tool | other
            $t->string('unit', 8)->default('pcs'); // pcs | m
            $t->boolean('serial_tracked')->default(false); // one row in inventory_serials per unit (ONU, router)
            $t->unsignedInteger('reorder_level')->default(0);
            $t->boolean('is_active')->default(true);
            $t->dateTime('created_at');
        });

        // A unit that has its own serial number / MAC. Quantity-only items (cable, connectors) never appear here.
        Schema::connection('tenant')->create('inventory_serials', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('item_id');
            $t->string('serial', 64)->unique();
            $t->string('status', 12); // in_stock | with_staff | installed | damaged | lost
            $t->unsignedBigInteger('holder_user_id')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('updated_at');
            $t->index(['item_id', 'status']);
            $t->foreign('item_id')->references('id')->on('inventory_items');
        });

        // Append-only: stock is the sum of these rows. A mistake is fixed with a new row, never an edit.
        Schema::connection('tenant')->create('inventory_moves', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('item_id');
            $t->string('kind', 12); // receive | issue | return | install | recover | damage | adjust
            $t->unsignedInteger('units'); // how many units this move was about
            $t->integer('quantity'); // signed change of the warehouse (store) quantity; 0 when it only moved between staff and customer
            $t->unsignedBigInteger('serial_id')->nullable();
            $t->unsignedBigInteger('holder_user_id')->nullable(); // staff who took it / brought it back
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('unit_cost_minor')->nullable();
            $t->string('supplier', 120)->nullable();
            $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('created_by');
            $t->dateTime('created_at');
            $t->index(['item_id', 'created_at']);
            $t->index(['holder_user_id', 'item_id']);
            $t->foreign('item_id')->references('id')->on('inventory_items');
        });

        // What each staff member is carrying (issued, not yet installed or returned).
        Schema::connection('tenant')->create('inventory_holdings', function (Blueprint $t): void {
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('item_id');
            $t->integer('quantity');
            $t->primary(['user_id', 'item_id']);
            $t->foreign('item_id')->references('id')->on('inventory_items');
        });
    }

    public function down(): void
    {
        foreach (['inventory_holdings', 'inventory_moves', 'inventory_serials', 'inventory_items'] as $table) {
            Schema::connection('tenant')->dropIfExists($table);
        }
    }
};
