<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->foreignId('reversal_id')
                ->nullable()
                ->constrained('stock_document_reversals')
                ->noActionOnDelete();

            $table->foreignId('reverses_movement_id')
                ->nullable()
                ->unique()
                ->constrained('stock_movements')
                ->noActionOnDelete();

            $table->dropUnique(['stock_document_line_id']);
            $table->unique(['reversal_id', 'stock_document_line_id']);
        });

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX stock_movements_original_line_unique
            ON stock_movements (stock_document_line_id)
            WHERE reversal_id IS NULL
        SQL
        );

        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_type_check');

        DB::statement(<<<'SQL'
            ALTER TABLE stock_movements
            ADD CONSTRAINT stock_movements_type_check
            CHECK (type IN ('receipt', 'issue', 'reversal'))
        SQL
        );

        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_delta_sign_matches_type');

        DB::statement(<<<'SQL'
            ALTER TABLE stock_movements
            ADD CONSTRAINT stock_movements_delta_sign_matches_type
            CHECK (
                (type = 'receipt' AND quantity_delta > 0)
                OR (type = 'issue' AND quantity_delta < 0)
                OR (type = 'reversal' AND quantity_delta <> 0)
            )
        SQL
        );

        DB::statement(<<<'SQL'
            ALTER TABLE stock_movements
            ADD CONSTRAINT stock_movements_reversal_columns_match_type
            CHECK (
                (type = 'reversal' AND reversal_id IS NOT NULL AND reverses_movement_id IS NOT NULL)
                OR (type <> 'reversal' AND reversal_id IS NULL AND reverses_movement_id IS NULL)
            )
        SQL
        );

        DB::statement(<<<'SQL'
            ALTER TABLE stock_movements
            ADD CONSTRAINT stock_movements_not_self_reversing
            CHECK (reverses_movement_id IS NULL OR reverses_movement_id <> id)
        SQL
        );
    }

    public function down(): void
    {
        if (DB::table('stock_document_reversals')
                ->exists()
            ||
            DB::table('stock_movements')
                ->where('type', 'reversal')
                ->exists()) {
            throw new LogicException('Cannot roll back reversal persistence while reversal history exists.');
        }

        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_not_self_reversing');
        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_reversal_columns_match_type');
        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_delta_sign_matches_type');
        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_type_check');

        DB::statement(<<<'SQL'
            ALTER TABLE stock_movements
            ADD CONSTRAINT stock_movements_type_check
            CHECK (type IN ('receipt', 'issue'))
        SQL
        );

        DB::statement(<<<'SQL'
            ALTER TABLE stock_movements
            ADD CONSTRAINT stock_movements_delta_sign_matches_type
            CHECK (
                (type = 'receipt' AND quantity_delta > 0)
                OR (type = 'issue' AND quantity_delta < 0)
            )
        SQL
        );

        DB::statement('DROP INDEX stock_movements_original_line_unique');

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropUnique(['reversal_id', 'stock_document_line_id']);
            $table->unique('stock_document_line_id');

            $table->dropForeign(['reverses_movement_id']);
            $table->dropUnique(['reverses_movement_id']);
            $table->dropForeign(['reversal_id']);
            $table->dropColumn(['reversal_id', 'reverses_movement_id']);
        });
    }
};
