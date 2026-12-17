<?php

namespace Tests\Unit\Models;

use App\Models\Supplier;
use Tests\TestCase;

class SupplierTest extends TestCase
{
    public function test_new_supplier_is_active_by_default(): void
    {
        $this->assertTrue((new Supplier)->is_active);
    }

    public function test_activity_is_cast_to_boolean(): void
    {
        $supplier = new Supplier;

        $supplier->setRawAttributes(['is_active' => 0]);
        $this->assertFalse($supplier->is_active);

        $supplier->setRawAttributes(['is_active' => 1]);
        $this->assertTrue($supplier->is_active);
    }

    public function test_only_supplier_details_are_mass_assignable(): void
    {
        $supplier = new Supplier;

        $this->assertEqualsCanonicalizing(
            ['name', 'contact_name', 'email', 'phone', 'address'],
            $supplier->getFillable(),
        );

        foreach (['id', 'is_active', 'created_at', 'updated_at'] as $attribute) {
            $this->assertFalse($supplier->isFillable($attribute));
        }
    }
}
