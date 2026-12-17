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
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')
                ->constrained();
            $table->string('sku', length: 64)
                ->unique();
            $table->string('name');
            $table->text('description')
                ->nullable();
            $table->enum('unit', ['pcs', 'kg', 'm', 'l']);
            $table->boolean('is_active')
                ->default(true);
            $table->timestamps();
        });

        DB::statement("
            ALTER TABLE products
            ADD CONSTRAINT products_sku_canonical_check
            CHECK (sku ~ '^[A-Z0-9_.-]{1,64}$')
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
