<?php

namespace Tests\Feature\Database;

use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Models\StockDocument;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StockDocumentConstraintsTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_document_defaults_to_draft_and_guards_business_attributes(): void
    {
        $document = new StockDocument;

        $this->assertSame(StockDocumentStatus::Draft, $document->status);
        $this->assertSame(1, $document->lock_version);

        foreach (
            [
                'type',
                'status',
                'lock_version',
                'warehouse_id',
                'supplier_id',
                'created_by',
                'posted_by',
                'posted_at',
                'external_reference',
                'reason',
                'warehouse_code_snapshot',
                'warehouse_name_snapshot',
                'supplier_name_snapshot',
            ] as $attribute
        ) {
            $this->assertFalse($document->isFillable($attribute));
        }
    }

    public function test_receipt_factory_persists_draft_with_required_relationships(): void
    {
        $warehouse =
            Warehouse::factory()
                ->create();
        $supplier =
            Supplier::factory()
                ->create();
        $creator =
            User::factory()
                ->create();
        $document =
            StockDocument::factory()
                ->create([
                    'warehouse_id' => $warehouse->id,
                    'supplier_id' => $supplier->id,
                    'created_by' => $creator->id,
                    'external_reference' => 'SUP-DELIVERY-001',
                ])
                ->refresh();

        $this->assertSame(StockDocumentType::Receipt, $document->type);
        $this->assertSame(StockDocumentStatus::Draft, $document->status);
        $this->assertSame(1, $document->lock_version);
        $this->assertTrue($document->warehouse->is($warehouse));
        $this->assertTrue($document->supplier->is($supplier));
        $this->assertTrue($document->creator->is($creator));
        $this->assertSame('SUP-DELIVERY-001', $document->external_reference);
        $this->assertSame(sprintf('REC-%06d', $document->id), $document->documentNumber());
        $this->assertNull($document->posted_by);
        $this->assertNull($document->posted_at);
        $this->assertNull($document->reason);
        $this->assertNull($document->warehouse_code_snapshot);
        $this->assertNull($document->warehouse_name_snapshot);
        $this->assertNull($document->supplier_name_snapshot);
        $this->assertSame(0,
            $document->lines()
                ->count());
        $this->assertInstanceOf(CarbonImmutable::class, $document->created_at);
        $this->assertInstanceOf(CarbonImmutable::class, $document->updated_at);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_database_defaults_to_draft_and_initial_version(): void
    {
        DB::table('stock_documents')
            ->insert($this->receiptData());

        $document =
            StockDocument::query()
                ->sole();

        $this->assertSame(StockDocumentStatus::Draft, $document->status);
        $this->assertSame(1, $document->lock_version);
        $this->assertNull($document->external_reference);
    }

    public function test_document_number_is_stable_and_uses_the_type_prefix(): void
    {
        $receipt =
            StockDocument::factory()
                ->create()
                ->refresh();

        $issueData = array_replace($this->receiptData(), [
            'type' => 'issue',
            'supplier_id' => null,
            'reason' => 'Workshop consumption',
        ]);
        $issueId =
            DB::table('stock_documents')
                ->insertGetId($issueData);
        $issue =
            StockDocument::query()
                ->findOrFail($issueId);

        $this->assertSame(StockDocumentType::Issue, $issue->type);
        $this->assertSame(sprintf('ISS-%06d', $issue->id), $issue->documentNumber());
        $this->assertSame(sprintf('REC-%06d', $receipt->id),
            $receipt->refresh()
                ->documentNumber());
        $this->assertNotSame($receipt->documentNumber(), $issue->documentNumber());
    }

    public function test_external_supplier_reference_is_not_a_unique_document_identifier(): void
    {
        $data = array_replace($this->receiptData(), ['external_reference' => 'DELIVERY-123']);

        DB::table('stock_documents')
            ->insert($data);
        DB::table('stock_documents')
            ->insert($data);

        $this->assertDatabaseCount('stock_documents', 2);
    }

    public function test_posted_receipt_can_store_execution_metadata_and_historical_labels(): void
    {
        $poster =
            User::factory()
                ->create();
        DB::table('stock_documents')
            ->insert(array_replace($this->receiptData(), [
                'status' => 'posted',
                'lock_version' => 2,
                'posted_by' => $poster->id,
                'posted_at' => now(),
                'warehouse_code_snapshot' => 'WH-OLD',
                'warehouse_name_snapshot' => 'Original Warehouse',
                'supplier_name_snapshot' => 'Original Supplier',
            ]));

        $document =
            StockDocument::query()
                ->sole();

        $this->assertSame(StockDocumentStatus::Posted, $document->status);
        $this->assertSame(2, $document->lock_version);
        $this->assertTrue($document->poster->is($poster));
        $this->assertInstanceOf(CarbonImmutable::class, $document->posted_at);
        $this->assertSame('WH-OLD', $document->warehouse_code_snapshot);
        $this->assertSame('Original Warehouse', $document->warehouse_name_snapshot);
        $this->assertSame('Original Supplier', $document->supplier_name_snapshot);
    }

    public static function invalidReceiptData(): array
    {
        return [
            'unknown document type' => [['type' => 'transfer'], '23514'],
            'unknown lifecycle status' => [['status' => 'cancelled'], '23514'],
            'null type' => [['type' => null], '23502'],
            'null status' => [['status' => null], '23502'],
            'zero version' => [['lock_version' => 0], '23514'],
            'negative version' => [['lock_version' => -1], '23514'],
            'null version' => [['lock_version' => null], '23502'],
            'missing warehouse' => [['warehouse_id' => null], '23502'],
            'unknown warehouse' => [['warehouse_id' => -1], '23503'],
            'missing creator' => [['created_by' => null], '23502'],
            'unknown creator' => [['created_by' => -1], '23503'],
            'receipt without supplier' => [['supplier_id' => null], '23514'],
            'unknown supplier' => [['supplier_id' => -1], '23503'],
            'receipt with issue reason' => [['reason' => 'Workshop consumption'], '23514'],
            'issue with supplier' => [['type' => 'issue', 'reason' => 'Workshop consumption'], '23514'],
            'issue without reason' => [['type' => 'issue', 'supplier_id' => null], '23514'],
            'issue with blank reason' => [['type' => 'issue', 'supplier_id' => null, 'reason' => '   '], '23514'],
            'posted without execution metadata' => [['status' => 'posted'], '23514'],
            'reversed without execution metadata' => [['status' => 'reversed'], '23514'],
            'draft with warehouse snapshot' => [['warehouse_name_snapshot' => 'Unexpected label'], '23514'],
        ];
    }

    #[DataProvider('invalidReceiptData')]
    public function test_database_rejects_invalid_document_data(array $overrides, string $sqlState): void
    {
        $this->assertInsertRejected(array_replace($this->receiptData(), $overrides), $sqlState);

        $this->assertDatabaseCount('stock_documents', 0);
    }

    public function test_posted_receipt_requires_complete_historical_labels(): void
    {
        $this->assertInsertRejected(array_replace($this->receiptData(), [
            'status' => 'posted',
            'posted_by' => User::factory()
                ->create()->id,
            'posted_at' => now(),
            'warehouse_code_snapshot' => 'WH-01',
            'warehouse_name_snapshot' => 'Warehouse One',
        ]), '23514');

        $this->assertDatabaseCount('stock_documents', 0);
    }

    public static function referencedTables(): array
    {
        return [
            'warehouse' => ['warehouses', 'warehouse_id'],
            'supplier' => ['suppliers', 'supplier_id'],
            'creator' => ['users', 'created_by'],
        ];
    }

    #[DataProvider('referencedTables')]
    public function test_database_prevents_deletion_of_referenced_document_parent(
        string $table,
        string $foreignKey
    ): void {
        $data = $this->receiptData();
        DB::table('stock_documents')
            ->insert($data);

        try {
            DB::transaction(function () use ($data, $table, $foreignKey): void {
                DB::table($table)
                    ->where('id', $data[$foreignKey])
                    ->delete();
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23503', (string) $exception->getCode());
        }

        $this->assertDatabaseCount('stock_documents', 1);
        $this->assertDatabaseHas($table, ['id' => $data[$foreignKey]]);
    }

    private function receiptData(): array
    {
        return [
            'type' => 'receipt',
            'warehouse_id' => Warehouse::factory()
                ->create()->id,
            'supplier_id' => Supplier::factory()
                ->create()->id,
            'created_by' => User::factory()
                ->create()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function assertInsertRejected(array $data, string $sqlState): void
    {
        try {
            DB::transaction(function () use ($data): void {
                DB::table('stock_documents')
                    ->insert($data);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, (string) $exception->getCode());
        }
    }

    public function test_posted_creates_valid_posted_receipt(): void
    {
        $document =
            StockDocument::factory()
                ->posted()
                ->create();

        $this->assertSame(StockDocumentType::Receipt, $document->type);
        $this->assertSame(StockDocumentStatus::Posted, $document->status);
        $this->assertSame(2, $document->lock_version);
        $this->assertNotNull($document->supplier_id);
        $this->assertNull($document->reason);
        $this->assertNotNull($document->posted_by);
        $this->assertNotNull($document->posted_at);
        $this->assertNotNull($document->warehouse_code_snapshot);
        $this->assertNotNull($document->warehouse_name_snapshot);
        $this->assertNotNull($document->supplier_name_snapshot);
    }

    public function test_issue_then_posted_creates_valid_posted_issue(): void
    {
        $document =
            StockDocument::factory()
                ->issue()
                ->posted()
                ->create();

        $this->assertSame(StockDocumentType::Issue, $document->type);
        $this->assertSame(StockDocumentStatus::Posted, $document->status);
        $this->assertNull($document->supplier_id);
        $this->assertNotEmpty($document->reason);
        $this->assertNull($document->supplier_name_snapshot);
        $this->assertNotNull($document->warehouse_code_snapshot);
    }

    public function test_posted_then_issue_creates_the_same_valid_posted_issue(): void
    {
        $document =
            StockDocument::factory()
                ->posted()
                ->issue()
                ->create();

        $this->assertSame(StockDocumentType::Issue, $document->type);
        $this->assertSame(StockDocumentStatus::Posted, $document->status);
        $this->assertNull($document->supplier_id);
        $this->assertNotEmpty($document->reason);
        $this->assertNull($document->supplier_name_snapshot);
    }

    public function test_reversed_creates_valid_reversed_receipt(): void
    {
        $document =
            StockDocument::factory()
                ->reversed()
                ->create();

        $this->assertSame(StockDocumentStatus::Reversed, $document->status);
        $this->assertSame(3, $document->lock_version);
        $this->assertNotNull($document->posted_by);
        $this->assertNotNull($document->posted_at);
        $this->assertNotNull($document->supplier_name_snapshot);
    }
}
