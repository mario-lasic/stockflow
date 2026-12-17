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
        Schema::create('inventory_minimums', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')
                ->constrained()
                ->noActionOnDelete();
            $table->foreignId('warehouse_id')
                ->constrained()
                ->noActionOnDelete();
            $table->decimal('minimum_quantity', 15, 3);
            $table->timestamps();

            $table->unique(['product_id', 'warehouse_id']);
        });

        DB::statement(
            'ALTER TABLE inventory_minimums
             ADD CONSTRAINT inventory_minimums_quantity_non_negative
             CHECK (minimum_quantity >= 0)'
        );

        DB::statement(
            "ALTER TABLE inventory_minimums
             ADD CONSTRAINT inventory_minimums_quantity_not_nan
             CHECK (minimum_quantity <> 'NaN'::numeric)"
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_minimums');
    }
};
