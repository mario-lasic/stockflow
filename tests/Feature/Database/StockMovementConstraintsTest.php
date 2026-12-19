<?php

namespace Tests\Feature\Database;

use App\Enums\StockMovementType;
use App\Enums\UnitOfMeasurement;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\StockMovement;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StockMovementConstraintsTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_factory_persists_a_coherent_receipt_movement_fixture(): void
    {
        $movement = StockMovement::factory()->create()->refresh();

        $this->assertSame(StockMovementType::Receipt, $movement->type);
        $this->assertSame(UnitOfMeasurement::Piece, $movement->unit);
        $this->assertSame('1.000', $movement->quantity_delta);
        $this->assertSame($movement->document->id, $movement->line->stock_document_id);
        $this->assertSame($movement->product->id, $movement->line->product_id);
        $this->assertSame($movement->warehouse->id, $movement->document->warehouse_id);
        $this->assertSame($movement->actor->id, $movement->document->posted_by);
        $this->assertSame('posted', $movement->document->status->value);
        $this->assertInstanceOf(CarbonImmutable::class, $movement->occurred_at);
        $this->assertEquals($movement->document->posted_at, $movement->occurred_at);
        $this->assertFalse($movement->usesTimestamps());

        // Persistence fixtures do not represent operational posting.
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_movement_business_attributes_are_guarded(): void
    {
        $movement = new StockMovement;

        foreach ([
            'stock_document_id',
            'stock_document_line_id',
            'product_id',
            'warehouse_id',
            'actor_id',
            'type',
            'unit',
            'quantity_delta',
            'occurred_at',
        ] as $attribute) {
            $this->assertFalse($movement->isFillable($attribute));
        }
    }

    public static function exactDeltas(): array
    {
        return [
            'smallest receipt' => ['receipt', 'kg', '0.001', '0.001'],
            'receipt canonical scale' => ['receipt', 'kg', '1.1', '1.100'],
            'receipt maximum' => ['receipt', 'kg', '999999999999.999', '999999999999.999'],
            'smallest issue' => ['issue', 'kg', '-0.001', '-0.001'],
            'issue canonical scale' => ['issue', 'kg', '-1.1', '-1.100'],
            'issue maximum magnitude' => ['issue', 'kg', '-999999999999.999', '-999999999999.999'],
            'whole pieces received' => ['receipt', 'pcs', '2', '2.000'],
            'whole pieces issued' => ['issue', 'pcs', '-2', '-2.000'],
        ];
    }

    #[DataProvider('exactDeltas')]
    public function test_database_round_trip_returns_exact_signed_decimal_string(
        string $type,
        string $unit,
        string $quantity,
        string $expected,
    ): void {
        $data = $this->movementData($type, $unit, ltrim($quantity, '-'));
        $id = DB::table('stock_movements')->insertGetId(array_replace($data, ['quantity_delta' => $quantity]));

        $movement = StockMovement::query()->findOrFail($id);

        $this->assertSame($expected, $movement->quantity_delta);
        $this->assertSame(StockMovementType::from($type), $movement->type);
        $this->assertSame(UnitOfMeasurement::from($unit), $movement->unit);
        $this->assertSame($data['stock_document_id'], $movement->document->id);
        $this->assertSame($data['stock_document_line_id'], $movement->line->id);
        $this->assertSame($data['product_id'], $movement->product->id);
        $this->assertSame($data['warehouse_id'], $movement->warehouse->id);
        $this->assertSame($data['actor_id'], $movement->actor->id);
    }

    public function test_a_line_has_at_most_one_original_movement(): void
    {
        $data = $this->movementData();

        DB::table('stock_movements')->insert($data);
        $this->assertInsertRejected($data, '23505');

        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_distinct_documents_can_record_movements_for_the_same_pair(): void
    {
        $first = $this->movementData();
        $document = StockDocument::factory()->posted()->create([
            'warehouse_id' => $first['warehouse_id'],
        ]);
        $line = StockDocumentLine::factory()->create([
            'stock_document_id' => $document->id,
            'product_id' => $first['product_id'],
            'unit' => UnitOfMeasurement::Kilogram,
            'quantity' => '0.125',
        ]);

        DB::table('stock_movements')->insert($first);
        DB::table('stock_movements')->insert(array_replace($first, [
            'stock_document_id' => $document->id,
            'stock_document_line_id' => $line->id,
            'actor_id' => $document->posted_by,
            'quantity_delta' => '0.125',
            'occurred_at' => $document->posted_at,
        ]));

        $this->assertDatabaseCount('stock_movements', 2);
    }

    public static function invalidMovementData(): array
    {
        return [
            'missing document' => [['stock_document_id' => null], '23502'],
            'unknown document' => [['stock_document_id' => -1], '23503'],
            'missing line' => [['stock_document_line_id' => null], '23502'],
            'unknown line' => [['stock_document_line_id' => -1], '23503'],
            'missing product' => [['product_id' => null], '23502'],
            'unknown product' => [['product_id' => -1], '23503'],
            'missing warehouse' => [['warehouse_id' => null], '23502'],
            'unknown warehouse' => [['warehouse_id' => -1], '23503'],
            'missing actor' => [['actor_id' => null], '23502'],
            'unknown actor' => [['actor_id' => -1], '23503'],
            'missing execution time' => [['occurred_at' => null], '23502'],
            'missing movement type' => [['type' => null], '23502'],
            'unknown movement type' => [['type' => 'unknown'], '23514'],
            'missing unit' => [['unit' => null], '23502'],
            'unknown unit' => [['unit' => 'box'], '23514'],
            'missing delta' => [['quantity_delta' => null], '23502'],
            'zero delta' => [['quantity_delta' => '0.000'], '23514'],
            'negative receipt' => [['quantity_delta' => '-1.125'], '23514'],
            'positive issue' => [['type' => 'issue', 'quantity_delta' => '1.125'], '23514'],
            'not a number' => [['quantity_delta' => 'NaN'], '23514'],
            'positive overflow' => [['quantity_delta' => '1000000000000.000'], '22003'],
            'negative overflow' => [['type' => 'issue', 'quantity_delta' => '-1000000000000.000'], '22003'],
            'fractional pieces received' => [['unit' => 'pcs', 'quantity_delta' => '1.125'], '23514'],
            'fractional pieces issued' => [['unit' => 'pcs', 'type' => 'issue', 'quantity_delta' => '-1.125'], '23514'],
        ];
    }

    #[DataProvider('invalidMovementData')]
    public function test_database_rejects_invalid_movement_data(array $overrides, string $sqlState): void
    {
        $this->assertInsertRejected(array_replace($this->movementData(), $overrides), $sqlState);

        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_database_prevents_deleting_a_line_referenced_by_a_movement(): void
    {
        $data = $this->movementData();
        DB::table('stock_movements')->insert($data);

        try {
            DB::transaction(function () use ($data): void {
                DB::table('stock_document_lines')->where('id', $data['stock_document_line_id'])->delete();
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23503', (string) $exception->getCode());
        }

        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('stock_document_lines', ['id' => $data['stock_document_line_id']]);
    }

    public function test_persisted_movement_cannot_be_updated_through_eloquent_model(): void
    {
        $movement = StockMovement::factory()->create();

        try {
            $movement->forceFill(['quantity_delta' => '2.000'])->save();

            $this->fail('Expected LogicException was not thrown.');
        } catch (LogicException) {
            $this->assertSame('1.000', $movement->refresh()->quantity_delta);
        }
    }

    public function test_persisted_movement_cannot_be_deleted_through_eloquent_model(): void
    {
        $movement = StockMovement::factory()->create();

        try {
            $movement->delete();

            $this->fail('Expected LogicException was not thrown.');
        } catch (LogicException) {
            $this->assertModelExists($movement);
        }
    }

    private function movementData(string $type = 'receipt', string $unit = 'kg', string $quantity = '1.125'): array
    {
        $factory = StockDocument::factory();
        $document = ($type === 'issue' ? $factory->issue() : $factory->receipt())->posted()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::from($unit)]);
        $line = StockDocumentLine::factory()->create([
            'stock_document_id' => $document->id,
            'product_id' => $product->id,
            'unit' => UnitOfMeasurement::from($unit),
            'quantity' => $quantity,
            'product_sku_snapshot' => $product->sku,
            'product_name_snapshot' => $product->name,
        ]);

        return [
            'stock_document_id' => $document->id,
            'stock_document_line_id' => $line->id,
            'product_id' => $product->id,
            'warehouse_id' => $document->warehouse_id,
            'actor_id' => $document->posted_by,
            'type' => $type,
            'unit' => $unit,
            'quantity_delta' => $type === 'issue' ? '-'.$quantity : $quantity,
            'occurred_at' => $document->posted_at,
        ];
    }

    private function assertInsertRejected(array $data, string $sqlState): void
    {
        try {
            DB::transaction(function () use ($data): void {
                DB::table('stock_movements')->insert($data);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, (string) $exception->getCode());
        }
    }
}
