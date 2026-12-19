<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_document_lines', function (Blueprint $table) {
            $table->id();

            $table->foreignId('stock_document_id')
                ->constrained()
                ->noActionOnDelete();
            $table->foreignId('product_id')
                ->constrained()
                ->noActionOnDelete();

            $table->enum('unit', ['pcs', 'm', 'kg', 'l']);
            $table->decimal('quantity', 15, 3);

            $table->string('product_sku_snapshot', 64)
                ->nullable();
            $table->string('product_name_snapshot', 255)
                ->nullable();

            $table->timestamps();

            $table->unique(['stock_document_id', 'product_id']);
            $table->index('product_id');
        });

        DB::statement("
            ALTER TABLE stock_document_lines
            ADD CONSTRAINT stock_document_lines_quantity_valid_check
            CHECK (quantity <> 'NaN'::numeric AND quantity > 0)
        ");

        DB::statement("
            ALTER TABLE stock_document_lines
            ADD CONSTRAINT stock_document_lines_pcs_integer_check
            CHECK (unit <> 'pcs' OR quantity = trunc(quantity))
        ");

        DB::statement('
            ALTER TABLE stock_document_lines
            ADD CONSTRAINT stock_document_lines_snapshots_together_check
            CHECK ((product_sku_snapshot IS NULL) = (product_name_snapshot IS NULL))
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_document_lines');
    }
};
