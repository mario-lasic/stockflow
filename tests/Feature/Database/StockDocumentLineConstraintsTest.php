<?php

namespace Tests\Feature\Database;

use App\Enums\UnitOfMeasurement;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StockDocumentLineConstraintsTest extends TestCase
{
    use RefreshDatabase;

    public function test_line_factory_persists_exact_quantity_unit_and_relationships(): void
    {
        $document = StockDocument::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);

        $line = StockDocumentLine::factory()->create([
            'stock_document_id' => $document->id,
            'product_id' => $product->id,
            'unit' => UnitOfMeasurement::Kilogram,
            'quantity' => '1.125',
        ])->refresh();

        $this->assertSame('1.125', $line->quantity);
        $this->assertSame(UnitOfMeasurement::Kilogram, $line->unit);
        $this->assertTrue($line->document->is($document));
        $this->assertTrue($line->product->is($product));
        $this->assertTrue($document->lines()->sole()->is($line));
        $this->assertNull($line->product_sku_snapshot);
        $this->assertNull($line->product_name_snapshot);
        $this->assertInstanceOf(CarbonImmutable::class, $line->created_at);
        $this->assertInstanceOf(CarbonImmutable::class, $line->updated_at);
    }

    public function test_line_business_attributes_are_guarded(): void
    {
        $line = new StockDocumentLine;

        foreach (['stock_document_id', 'product_id', 'quantity', 'unit', 'product_sku_snapshot', 'product_name_snapshot'] as $attribute) {
            $this->assertFalse($line->isFillable($attribute));
        }
    }

    public function test_draft_can_have_multiple_distinct_product_lines_without_inventory_writes(): void
    {
        $document = StockDocument::factory()->create();
        $kilograms = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $pieces = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);

        StockDocumentLine::factory()->create([
            'stock_document_id' => $document->id,
            'product_id' => $kilograms->id,
            'unit' => UnitOfMeasurement::Kilogram,
            'quantity' => '1.125',
        ]);
        StockDocumentLine::factory()->create([
            'stock_document_id' => $document->id,
            'product_id' => $pieces->id,
            'unit' => UnitOfMeasurement::Piece,
            'quantity' => '2.000',
        ]);

        $this->assertSame(2, $document->lines()->count());
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('inventory_minimums', 0);
    }

    public function test_document_line_quantity_is_exact_at_storage_boundaries(): void
    {
        $firstId = DB::table('stock_document_lines')->insertGetId(array_replace($this->lineData(), ['quantity' => '0.001']));
        $secondId = DB::table('stock_document_lines')->insertGetId(array_replace($this->lineData(), ['quantity' => '999999999999.999']));

        $this->assertSame('0.001', StockDocumentLine::query()->findOrFail($firstId)->quantity);
        $this->assertSame('999999999999.999', StockDocumentLine::query()->findOrFail($secondId)->quantity);
    }

    public function test_duplicate_product_is_rejected_within_the_same_document(): void
    {
        $data = $this->lineData();

        DB::table('stock_document_lines')->insert($data);
        $this->assertInsertRejected($data, '23505');

        $this->assertDatabaseCount('stock_document_lines', 1);
    }

    public function test_same_product_can_appear_on_distinct_documents(): void
    {
        $data = $this->lineData();
        DB::table('stock_document_lines')->insert($data);
        DB::table('stock_document_lines')->insert(array_replace($data, [
            'stock_document_id' => StockDocument::factory()->create()->id,
        ]));

        $this->assertDatabaseCount('stock_document_lines', 2);
    }

    public function test_product_labels_can_be_stored_as_a_complete_snapshot(): void
    {
        $data = $this->lineData();
        $document = StockDocument::query()->findOrFail($data['stock_document_id']);
        DB::table('stock_documents')->where('id', $document->id)->update([
            'status' => 'posted',
            'posted_by' => $document->created_by,
            'posted_at' => now(),
            'warehouse_code_snapshot' => 'WH-01',
            'warehouse_name_snapshot' => 'Warehouse One',
            'supplier_name_snapshot' => 'Original Supplier',
        ]);
        DB::table('stock_document_lines')->insert(array_replace($data, [
            'product_sku_snapshot' => 'ORIGINAL-01',
            'product_name_snapshot' => 'Original Product Name',
        ]));

        $line = StockDocumentLine::query()->sole();
        $this->assertSame('ORIGINAL-01', $line->product_sku_snapshot);
        $this->assertSame('Original Product Name', $line->product_name_snapshot);
    }

    public function test_line_preserves_the_unit_captured_at_draft_creation(): void
    {
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $line = StockDocumentLine::factory()->create([
            'product_id' => $product->id,
            'unit' => UnitOfMeasurement::Kilogram,
            'quantity' => '1.125',
        ]);

        DB::table('products')->where('id', $product->id)->update(['unit' => UnitOfMeasurement::Piece->value]);

        $this->assertSame(UnitOfMeasurement::Kilogram, $line->refresh()->unit);
        $this->assertSame('1.125', $line->quantity);
        $this->assertSame(UnitOfMeasurement::Piece, $line->product->unit);
    }

    public static function invalidLineData(): array
    {
        return [
            'missing document' => [['stock_document_id' => null], '23502'],
            'unknown document' => [['stock_document_id' => -1], '23503'],
            'missing product' => [['product_id' => null], '23502'],
            'unknown product' => [['product_id' => -1], '23503'],
            'null quantity' => [['quantity' => null], '23502'],
            'zero quantity' => [['quantity' => '0.000'], '23514'],
            'negative quantity' => [['quantity' => '-0.001'], '23514'],
            'not a number' => [['quantity' => 'NaN'], '23514'],
            'above storage limit' => [['quantity' => '1000000000000.000'], '22003'],
            'unknown unit' => [['unit' => 'box'], '23514'],
            'missing unit' => [['unit' => null], '23502'],
            'fractional pieces' => [['unit' => 'pcs', 'quantity' => '1.125'], '23514'],
            'partial SKU snapshot' => [['product_sku_snapshot' => 'HISTORIC-01'], '23514'],
            'partial name snapshot' => [['product_name_snapshot' => 'Historic Product'], '23514'],
        ];
    }

    #[DataProvider('invalidLineData')]
    public function test_database_rejects_invalid_line_data(array $overrides, string $sqlState): void
    {
        $this->assertInsertRejected(array_replace($this->lineData(), $overrides), $sqlState);

        $this->assertDatabaseCount('stock_document_lines', 0);
    }

    public static function referencedTables(): array
    {
        return [
            'document' => ['stock_documents', 'stock_document_id'],
            'product' => ['products', 'product_id'],
        ];
    }

    #[DataProvider('referencedTables')]
    public function test_database_prevents_deletion_of_referenced_line_parent(string $table, string $foreignKey): void
    {
        $data = $this->lineData();
        DB::table('stock_document_lines')->insert($data);

        try {
            DB::transaction(function () use ($data, $table, $foreignKey): void {
                DB::table($table)->where('id', $data[$foreignKey])->delete();
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23503', (string) $exception->getCode());
        }

        $this->assertDatabaseCount('stock_document_lines', 1);
        $this->assertDatabaseHas($table, ['id' => $data[$foreignKey]]);
    }

    private function lineData(): array
    {
        return [
            'stock_document_id' => StockDocument::factory()->create()->id,
            'product_id' => Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram])->id,
            'unit' => 'kg',
            'quantity' => '1.125',
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function assertInsertRejected(array $data, string $sqlState): void
    {
        try {
            DB::transaction(function () use ($data): void {
                DB::table('stock_document_lines')->insert($data);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, (string) $exception->getCode());
        }
    }
}
