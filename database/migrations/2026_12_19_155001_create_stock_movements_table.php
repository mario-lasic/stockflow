<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('stock_document_id')
                ->constrained('stock_documents')
                ->noActionOnDelete();

            $table->foreignId('stock_document_line_id')
                ->unique()
                ->constrained('stock_document_lines')
                ->noActionOnDelete();

            $table->foreignId('product_id')
                ->constrained('products')
                ->noActionOnDelete();

            $table->foreignId('warehouse_id')
                ->constrained('warehouses')
                ->noActionOnDelete();

            $table->foreignId('actor_id')
                ->constrained('users')
                ->noActionOnDelete();

            $table->enum('type', ['receipt', 'issue']);
            $table->enum('unit', ['pcs', 'kg', 'm', 'l']);
            $table->decimal('quantity_delta', 15, 3);
            $table->timestamp('occurred_at');

            $table->index(['product_id', 'warehouse_id']);
            $table->index(['warehouse_id', 'occurred_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE stock_movements
            ADD CONSTRAINT stock_movements_quantity_delta_not_nan
            CHECK (quantity_delta <> 'NaN'::numeric)
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE stock_movements
            ADD CONSTRAINT stock_movements_delta_sign_matches_type
            CHECK (
                (type = 'receipt' AND quantity_delta > 0)
                OR (type = 'issue' AND quantity_delta < 0)
            )
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE stock_movements
            ADD CONSTRAINT stock_movements_pcs_is_whole
            CHECK (unit <> 'pcs' OR quantity_delta = trunc(quantity_delta))
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
