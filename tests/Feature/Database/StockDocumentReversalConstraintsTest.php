<?php

namespace Tests\Feature\Database;

use App\Enums\StockMovementType;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\StockDocumentReversal;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StockDocumentReversalConstraintsTest extends TestCase
{
    use RefreshDatabase;

    public function test_reversal_has_separate_immutable_metadata_and_movement_provenance(): void
    {
        $original = StockMovement::factory()->create();
        $data = $this->reversalData($original);
        $reversal = new StockDocumentReversal;
        $reversal->forceFill($data)->save();

        $compensation = new StockMovement;
        $compensation->forceFill($this->compensationData($original, $reversal->id))->save();

        $reversal->refresh();
        $compensation->refresh();
        $original->refresh();

        $this->assertSame($original->stock_document_id, $reversal->document->id);
        $this->assertSame($data['actor_id'], $reversal->actor->id);
        $this->assertSame('Correction of posting', $reversal->reason);
        $this->assertInstanceOf(CarbonImmutable::class, $reversal->occurred_at);
        $this->assertFalse($reversal->usesTimestamps());
        $this->assertTrue(method_exists($original->document, 'reversal'));
        $this->assertNotNull($original->document->reversal);
        $this->assertSame($reversal->id, $original->document->reversal->id);
        $this->assertSame($compensation->id, $reversal->movements()->sole()->id);
        $this->assertSame(StockMovementType::Reversal, $compensation->type);
        $this->assertSame('-1.000', $compensation->quantity_delta);
        $this->assertNotNull($compensation->reversal);
        $this->assertNotNull($compensation->reversedMovement);
        $this->assertSame($reversal->id, $compensation->reversal->id);
        $this->assertSame($original->id, $compensation->reversedMovement->id);
        $this->assertSame($original->stock_document_line_id, $compensation->stock_document_line_id);
        $this->assertSame($original->product_id, $compensation->product_id);
        $this->assertSame($original->warehouse_id, $compensation->warehouse_id);
        $this->assertSame($original->unit, $compensation->unit);
        $this->assertSame($reversal->actor_id, $compensation->actor_id);
        $this->assertEquals($reversal->occurred_at, $compensation->occurred_at);
        $this->assertSame(StockMovementType::Receipt, $original->type);
        $this->assertSame('1.000', $original->quantity_delta);
        $this->assertNull($original->reversal_id);
        $this->assertNull($original->reverses_movement_id);

        // These are persistence fixtures, not a balance-changing business operation.
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_reversal_metadata_and_new_movement_fields_are_guarded(): void
    {
        $reversal = new StockDocumentReversal;
        foreach (['stock_document_id', 'actor_id', 'reason', 'occurred_at'] as $attribute) {
            $this->assertFalse($reversal->isFillable($attribute));
        }

        $movement = new StockMovement;
        $this->assertFalse($movement->isFillable('reversal_id'));
        $this->assertFalse($movement->isFillable('reverses_movement_id'));
    }

    public function test_only_one_reversal_record_can_reference_each_document(): void
    {
        $original = StockMovement::factory()->create();
        $data = $this->reversalData($original);

        DB::table('stock_document_reversals')->insert($data);
        $this->assertInsertRejected('stock_document_reversals', $data, '23505');

        $this->assertDatabaseCount('stock_document_reversals', 1);
    }

    public static function invalidReversals(): array
    {
        return [
            'missing document' => [['stock_document_id' => null], '23502'],
            'unknown document' => [['stock_document_id' => -1], '23503'],
            'missing actor' => [['actor_id' => null], '23502'],
            'unknown actor' => [['actor_id' => -1], '23503'],
            'missing reason' => [['reason' => null], '23502'],
            'empty reason' => [['reason' => ''], '23514'],
            'whitespace reason' => [['reason' => " \t\n "], '23514'],
            'long reason' => [['reason' => str_repeat('x', 1001)], '23514'],
            'missing time' => [['occurred_at' => null], '23502'],
        ];
    }

    #[DataProvider('invalidReversals')]
    public function test_database_rejects_invalid_reversal_metadata(array $overrides, string $sqlState): void
    {
        $original = StockMovement::factory()->create();

        $this->assertInsertRejected(
            'stock_document_reversals',
            array_replace($this->reversalData($original), $overrides),
            $sqlState,
        );

        $this->assertDatabaseCount('stock_document_reversals', 0);
    }

    public function test_a_movement_can_be_compensated_only_once(): void
    {
        $original = StockMovement::factory()->create();
        $id = DB::table('stock_document_reversals')->insertGetId($this->reversalData($original));
        $data = $this->compensationData($original, $id);

        DB::table('stock_movements')->insert($data);
        $this->assertInsertRejected('stock_movements', $data, '23505');

        $this->assertDatabaseCount('stock_movements', 2);
    }

    public static function invalidCompensations(): array
    {
        return [
            'missing reversal' => [['reversal_id' => null], '23514'],
            'missing original movement' => [['reverses_movement_id' => null], '23514'],
            'unknown reversal' => [['reversal_id' => -1], '23503'],
            'unknown original movement' => [['reverses_movement_id' => -1], '23503'],
            'zero delta' => [['quantity_delta' => '0.000'], '23514'],
            'NaN delta' => [['quantity_delta' => 'NaN'], '23514'],
            'fractional pieces' => [['quantity_delta' => '-0.500'], '23514'],
        ];
    }

    #[DataProvider('invalidCompensations')]
    public function test_database_rejects_invalid_compensation_data(array $overrides, string $sqlState): void
    {
        $original = StockMovement::factory()->create();
        $id = DB::table('stock_document_reversals')->insertGetId($this->reversalData($original));

        $this->assertInsertRejected(
            'stock_movements',
            array_replace($this->compensationData($original, $id), $overrides),
            $sqlState,
        );

        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_original_movement_cannot_carry_reversal_provenance(): void
    {
        $original = StockMovement::factory()->create();
        $id = DB::table('stock_document_reversals')->insertGetId($this->reversalData($original));
        $other = StockMovement::factory()->create();
        $data = $this->compensationData($other, $id);
        $data['type'] = 'receipt';
        $data['quantity_delta'] = '1.000';

        $this->assertInsertRejected('stock_movements', $data, '23514');
    }

    public function test_reversal_type_accepts_positive_compensation_for_an_issue(): void
    {
        // This is a schema fixture, not an actual posted issue.
        $document = StockDocument::factory()->issue()->posted()->create();
        $line = StockDocumentLine::factory()->create(['stock_document_id' => $document->id]);
        $original = new StockMovement;
        $original->forceFill([
            'stock_document_id' => $document->id,
            'stock_document_line_id' => $line->id,
            'product_id' => $line->product_id,
            'warehouse_id' => $document->warehouse_id,
            'actor_id' => $document->posted_by,
            'type' => StockMovementType::Issue,
            'unit' => $line->unit,
            'quantity_delta' => '-1.000',
            'occurred_at' => $document->posted_at,
        ])->save();

        $id = DB::table('stock_document_reversals')->insertGetId($this->reversalData($original));
        $data = array_replace($this->compensationData($original, $id), ['quantity_delta' => '1.000']);
        $movementId = DB::table('stock_movements')->insertGetId($data);

        $this->assertSame('1.000', StockMovement::query()->findOrFail($movementId)->quantity_delta);
    }

    public function test_reversal_cannot_be_updated_or_deleted_through_eloquent_model(): void
    {
        $original = StockMovement::factory()->create();
        $reversal = new StockDocumentReversal;
        $reversal->forceFill($this->reversalData($original))->save();

        try {
            $reversal->forceFill(['reason' => 'Changed'])->save();
            $this->fail('Expected LogicException was not thrown.');
        } catch (LogicException) {
            $this->assertSame('Correction of posting', $reversal->refresh()->reason);
        }

        try {
            $reversal->delete();
            $this->fail('Expected LogicException was not thrown.');
        } catch (LogicException) {
            $this->assertModelExists($reversal);
        }
    }

    public function test_referenced_reversal_and_original_movement_cannot_be_deleted(): void
    {
        $original = StockMovement::factory()->create();
        $id = DB::table('stock_document_reversals')->insertGetId($this->reversalData($original));
        DB::table('stock_movements')->insert($this->compensationData($original, $id));

        foreach (['stock_document_reversals' => $id, 'stock_movements' => $original->id] as $table => $key) {
            try {
                DB::transaction(function () use ($table, $key): void {
                    DB::table($table)->where('id', $key)->delete();
                });
                $this->fail('Expected QueryException was not thrown.');
            } catch (QueryException $exception) {
                $this->assertSame('23503', (string) $exception->getCode());
            }
        }

        $this->assertDatabaseCount('stock_document_reversals', 1);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    private function reversalData(StockMovement $original): array
    {
        return [
            'stock_document_id' => $original->stock_document_id,
            'actor_id' => User::factory()->create()->id,
            'reason' => 'Correction of posting',
            'occurred_at' => now()->toImmutable(),
        ];
    }

    private function compensationData(StockMovement $original, int $reversalId): array
    {
        $reversal = DB::table('stock_document_reversals')->where('id', $reversalId)->sole();

        return [
            'stock_document_id' => $original->stock_document_id,
            'stock_document_line_id' => $original->stock_document_line_id,
            'product_id' => $original->product_id,
            'warehouse_id' => $original->warehouse_id,
            'actor_id' => $reversal->actor_id,
            'reversal_id' => $reversalId,
            'reverses_movement_id' => $original->id,
            'type' => 'reversal',
            'unit' => $original->unit->value,
            'quantity_delta' => '-1.000',
            'occurred_at' => $reversal->occurred_at,
        ];
    }

    private function assertInsertRejected(string $table, array $data, string $sqlState): void
    {
        try {
            DB::transaction(function () use ($table, $data): void {
                DB::table($table)->insert($data);
            });
            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, (string) $exception->getCode());
        }
    }
}
