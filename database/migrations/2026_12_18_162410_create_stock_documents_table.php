<?php

use App\Enums\StockDocumentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_documents', function (Blueprint $table) {
            $table->id();

            $table->enum('type', ['receipt', 'issue']);
            $table->enum('status', ['draft', 'posted', 'reversed'])
                ->default(StockDocumentStatus::Draft->value);
            $table->unsignedInteger('lock_version')
                ->default(1);

            $table->foreignId('warehouse_id')
                ->constrained()
                ->noActionOnDelete();
            $table->foreignId('supplier_id')
                ->nullable()
                ->constrained()
                ->noActionOnDelete();

            $table->foreignId('created_by')
                ->constrained('users')
                ->noActionOnDelete();
            $table->foreignId('posted_by')
                ->nullable()
                ->constrained('users')
                ->noActionOnDelete();
            $table->timestamp('posted_at')
                ->nullable();

            $table->string('external_reference', 255)
                ->nullable();
            $table->text('reason')
                ->nullable();

            $table->string('warehouse_code_snapshot', 255)
                ->nullable();
            $table->string('warehouse_name_snapshot', 255)
                ->nullable();
            $table->string('supplier_name_snapshot', 255)
                ->nullable();

            $table->timestamps();

            $table->index(['warehouse_id', 'status', 'created_at']);
        });

        DB::statement('
            ALTER TABLE stock_documents
            ADD CONSTRAINT stock_documents_lock_version_check
            CHECK (lock_version >= 1)
        ');

        DB::statement("
            ALTER TABLE stock_documents
            ADD CONSTRAINT stock_documents_type_rules_check
            CHECK (
                (type = 'receipt'
                    AND supplier_id IS NOT NULL
                    AND reason IS NULL)
                OR
                (type = 'issue'
                    AND supplier_id IS NULL
                    AND reason IS NOT NULL
                    AND char_length(btrim(reason)) > 0)
            )
        ");

        DB::statement("
            ALTER TABLE stock_documents
            ADD CONSTRAINT stock_documents_posting_data_check
            CHECK (
                (status = 'draft'
                    AND posted_by IS NULL
                    AND posted_at IS NULL
                    AND warehouse_code_snapshot IS NULL
                    AND warehouse_name_snapshot IS NULL
                    AND supplier_name_snapshot IS NULL)
                OR
                (status IN ('posted', 'reversed')
                    AND posted_by IS NOT NULL
                    AND posted_at IS NOT NULL
                    AND warehouse_code_snapshot IS NOT NULL
                    AND warehouse_name_snapshot IS NOT NULL
                    AND (
                        (type = 'receipt' AND supplier_name_snapshot IS NOT NULL)
                        OR (type = 'issue' AND supplier_name_snapshot IS NULL)
                    ))
            )
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_documents');
    }
};
