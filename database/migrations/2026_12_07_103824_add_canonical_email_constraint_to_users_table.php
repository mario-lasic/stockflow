<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
        ALTER TABLE users
        ADD CONSTRAINT users_email_canonical_check
        CHECK (
            email = lower(
                btrim(email, chr(32) || chr(9) || chr(10) || chr(13) || chr(11))
                COLLATE pg_catalog."pg_unicode_fast"
            )
        )
    SQL
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_email_canonical_check');
    }
};
