<?php

namespace Tests\Feature\Database;

use App\Models\StockMovement;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StockMovementOriginalUniquenessTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_line_cannot_have_two_original_movements_with_different_types(): void
    {
        $original = StockMovement::factory()->create()->refresh();

        $data = $original->getAttributes();
        unset($data['id']);

        $data['type'] = 'issue';
        $data['quantity_delta'] = '-1.000';

        try {
            DB::transaction(function () use ($data): void {
                DB::table('stock_movements')->insert($data);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23505', (string) $exception->getCode());
        }

        $this->assertDatabaseCount('stock_movements', 1);
    }
}
