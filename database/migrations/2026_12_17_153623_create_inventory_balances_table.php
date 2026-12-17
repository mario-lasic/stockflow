<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products');
            $table->foreignId('warehouse_id')->constrained('warehouses');
            $table->decimal('quantity', 15, 3)->default(0);
            $table->timestamps();

            $table->unique(['product_id', 'warehouse_id']);
        });

        DB::statement(
            'ALTER TABLE inventory_balances
             ADD CONSTRAINT inventory_balances_quantity_non_negative
             CHECK (quantity >= 0)'
        );

        DB::statement(
            "ALTER TABLE inventory_balances
             ADD CONSTRAINT inventory_balances_quantity_not_nan
             CHECK (quantity <> 'NaN'::numeric)"
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_balances');
    }
};
