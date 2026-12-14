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
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)
                ->unique();
            $table->string('name');
            $table->string('address');
            $table->boolean('is_active')
                ->default(true);
            $table->timestamps();
        });

        DB::statement("
            ALTER TABLE warehouses
            ADD CONSTRAINT warehouses_code_canonical_check
            CHECK (code ~ '^[A-Z0-9-]{1,32}$')
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('warehouses');
    }
};
