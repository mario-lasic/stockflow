<?php

namespace Tests\Unit\Models;

use App\Enums\UnitOfMeasurement;
use App\Models\Product;
use Tests\TestCase;

class ProductTest extends TestCase
{
    public function test_new_product_is_active_by_default(): void
    {
        $this->assertTrue((new Product)->is_active);
    }

    public function test_activity_is_cast_to_boolean(): void
    {
        $product = new Product;
        $product->is_active = 0;
        $this->assertFalse($product->is_active);
        $product->is_active = 1;
        $this->assertTrue($product->is_active);
    }

    public function test_unit_is_cast_to_enum(): void
    {
        $product = new Product;
        $product->setRawAttributes(['unit' => 'kg']);

        $this->assertSame(UnitOfMeasurement::Kilogram, $product->unit);
    }

    public function test_unit_enum_contains_only_agreed_units(): void
    {
        $this->assertSame('pcs', UnitOfMeasurement::Piece->value);
        $this->assertSame('kg', UnitOfMeasurement::Kilogram->value);
        $this->assertSame('m', UnitOfMeasurement::Meter->value);
        $this->assertSame('l', UnitOfMeasurement::Liter->value);
        $this->assertCount(4, UnitOfMeasurement::cases());
    }
}
