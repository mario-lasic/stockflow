<?php

namespace Tests\Unit\Models;

use App\Models\Warehouse;
use Tests\TestCase;

class WarehouseTest extends TestCase
{
    public function test_new_warehouse_is_active_by_default(): void
    {
        $warehouse = new Warehouse;

        $this->assertTrue($warehouse->is_active);
    }

    public function test_warehouse_activity_status_is_cast_to_boolean(): void
    {
        $warehouse = new Warehouse;

        $warehouse->is_active = 0;

        $this->assertFalse($warehouse->is_active);

        $warehouse->is_active = 1;

        $this->assertTrue($warehouse->is_active);
    }
}
