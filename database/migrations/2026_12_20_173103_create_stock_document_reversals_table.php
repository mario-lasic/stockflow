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
        Schema::create('stock_document_reversals', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('stock_document_id')
                ->unique()
                ->constrained('stock_documents')
                ->noActionOnDelete();

            $table->foreignId('actor_id')
                ->constrained('users')
                ->noActionOnDelete();

            $table->text('reason');
            $table->timestamp('occurred_at');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE stock_document_reversals
            ADD CONSTRAINT stock_document_reversals_reason_check
            CHECK (
                reason ~ '[^[:space:]]'
                AND char_length(reason) <= 1000
            )
        SQL);
    }

    public function down(): void
    {
        if (DB::table('stock_document_reversals')->exists()) {
            throw new LogicException('Cannot roll back reversal persistence while reversal history exists.');
        }

        Schema::dropIfExists('stock_document_reversals');
    }
};
