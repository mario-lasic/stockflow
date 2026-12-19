<?php

namespace Tests\Feature\Receipts;

use App\Actions\Receipts\PostReceipt;
use App\Enums\StockDocumentStatus;
use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReceiptPostingUiTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return [
            'administrator' => [UserRole::Admin],
            'manager' => [UserRole::Manager],
            'operator' => [UserRole::Operator],
        ];
    }

    #[DataProvider('roles')]
    public function test_permitted_actor_posts_colleagues_receipt_and_reviews_exact_movements(UserRole $role): void
    {
        $actor = $this->signIn($role);
        $warehouse = Warehouse::factory()->create();
        if ($role !== UserRole::Admin) {
            $actor->warehouses()->attach($warehouse->id);
        }

        $receipt = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);
        $this->assertNotSame($actor->id, $receipt->created_by);
        $first = $this->addLine($receipt, UnitOfMeasurement::Kilogram, '1.125');
        $second = $this->addLine($receipt, UnitOfMeasurement::Piece, '2.000');
        $params = ['receiptId' => $receipt->id];

        $page = Livewire::test('pages::receipts.show', $params)
            ->assertSet('expectedVersion', 1)
            ->assertSeeHtml('data-test="post-receipt"')
            ->assertDontSeeHtml('data-test="receipt-stock-movements"');

        if ($role === UserRole::Operator) {
            $page->assertDontSeeHtml('data-test="edit-receipt"')
                ->assertDontSeeHtml('data-test="delete-receipt"');
        }

        $page->call('postReceipt')
            ->assertHasNoErrors()
            ->assertRedirect(route('receipts.show', $params));

        $this->assertSame(StockDocumentStatus::Posted, $receipt->refresh()->status);
        $this->assertSame(2, $receipt->lock_version);
        $this->assertSame($actor->id, $receipt->posted_by);
        $this->assertDatabaseCount('inventory_balances', 2);
        $this->assertDatabaseCount('stock_movements', 2);

        foreach ([$first, $second] as $line) {
            $balance = InventoryBalance::query()
                ->where('warehouse_id', $warehouse->id)
                ->where('product_id', $line->product_id)
                ->sole();
            $movement = StockMovement::query()
                ->where('stock_document_line_id', $line->id)
                ->sole();

            $this->assertSame($line->quantity, $balance->quantity);
            $this->assertSame($line->quantity, $movement->quantity_delta);
            $this->assertSame($actor->id, $movement->actor_id);
        }

        $historicalName = $first->product->name;
        $first->product->forceFill(['name' => 'Renamed after posting'])->save();

        $this->get(route('receipts.show', $params))->assertOk()
            ->assertSeeHtml('data-test="receipt-stock-movements"')
            ->assertSee('+1.125')
            ->assertSee('+2.000')
            ->assertSee($historicalName)
            ->assertDontSee('Renamed after posting')
            ->assertDontSeeHtml('data-test="post-receipt"')
            ->assertDontSeeHtml('data-test="edit-receipt"')
            ->assertDontSeeHtml('data-test="delete-receipt"');

        $this->get(route('receipts.edit', $params))->assertForbidden();
    }

    public function test_repeated_direct_post_reports_conflict_without_duplicate_stock(): void
    {
        $actor = $this->signIn(UserRole::Admin);
        $receipt = StockDocument::factory()->create();
        $this->addLine($receipt, UnitOfMeasurement::Kilogram, '1.125');

        app(PostReceipt::class)->handle($actor, $receipt, 1);

        Livewire::test('pages::receipts.show', ['receiptId' => $receipt->id])
            ->assertDontSeeHtml('data-test="post-receipt"')
            ->call('postReceipt')
            ->assertHasErrors(['document'])
            ->assertSee('This document has already been posted.');

        $this->assertSame(2, $receipt->refresh()->lock_version);
        $this->assertSame('1.125', InventoryBalance::query()->sole()->quantity);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_stale_review_requires_reload_before_posting(): void
    {
        $this->signIn(UserRole::Admin);
        $receipt = StockDocument::factory()->create();
        $this->addLine($receipt, UnitOfMeasurement::Piece, '2.000');
        $page = Livewire::test('pages::receipts.show', ['receiptId' => $receipt->id])
            ->assertSet('expectedVersion', 1);

        $receipt->forceFill(['lock_version' => 2, 'external_reference' => 'NEWER'])->save();

        $page->call('postReceipt')
            ->assertHasErrors(['lock_version'])
            ->assertSee('Reload receipt')
            ->assertSet('expectedVersion', 1);

        $this->assertSame(2, $receipt->refresh()->lock_version);
        $this->assertSame('NEWER', $receipt->external_reference);
        $this->assertSame(StockDocumentStatus::Draft, $receipt->status);
        $this->assertNoStockEffects();
    }

    public function test_empty_draft_displays_posting_error(): void
    {
        $this->signIn(UserRole::Admin);
        $receipt = StockDocument::factory()->create();

        Livewire::test('pages::receipts.show', ['receiptId' => $receipt->id])
            ->call('postReceipt')
            ->assertHasErrors(['lines'])
            ->assertSee('A document without lines cannot be posted.')
            ->assertSeeHtml('data-test="edit-receipt"');

        $this->assertSame(StockDocumentStatus::Draft, $receipt->refresh()->status);
        $this->assertNoStockEffects();
    }

    public function test_archived_supplier_error_is_visible_after_review(): void
    {
        $this->signIn(UserRole::Admin);
        $receipt = StockDocument::factory()->create();
        $this->addLine($receipt, UnitOfMeasurement::Piece, '1.000');
        $page = Livewire::test('pages::receipts.show', ['receiptId' => $receipt->id]);

        $receipt->supplier()->update(['is_active' => false]);

        $page->call('postReceipt')
            ->assertHasErrors(['supplier_id'])
            ->assertSee('The supplier is archived or missing.')
            ->assertSeeHtml('data-test="edit-receipt"');

        $this->assertSame(StockDocumentStatus::Draft, $receipt->refresh()->status);
        $this->assertNoStockEffects();
    }

    public function test_invalid_second_line_error_is_visible_and_first_line_is_not_applied(): void
    {
        $this->signIn(UserRole::Admin);
        $receipt = StockDocument::factory()->create();
        $this->addLine($receipt, UnitOfMeasurement::Piece, '2.000');
        $second = $this->addLine($receipt, UnitOfMeasurement::Kilogram, '1.125');
        $page = Livewire::test('pages::receipts.show', ['receiptId' => $receipt->id]);

        $second->product->forceFill(['is_active' => false])->save();

        $page->call('postReceipt')
            ->assertHasErrors(['lines.1.product_id'])
            ->assertSee('The product does not exist or is archived.')
            ->assertSeeHtml('data-test="receipt-action-errors"')
            ->assertSeeHtml('data-test="edit-receipt"');

        $this->assertSame(StockDocumentStatus::Draft, $receipt->refresh()->status);
        $this->assertNoStockEffects();
    }

    public function test_operator_loses_posting_access_when_assignment_is_revoked(): void
    {
        $actor = $this->signIn(UserRole::Operator);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $receipt = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);
        $this->addLine($receipt, UnitOfMeasurement::Piece, '1.000');

        $page = Livewire::test('pages::receipts.show', ['receiptId' => $receipt->id]);
        $actor->warehouses()->detach($warehouse->id);

        $page->call('postReceipt')->assertNotFound();
        $this->assertSame(StockDocumentStatus::Draft, $receipt->refresh()->status);
        $this->assertNoStockEffects();
    }

    public function test_receipt_detail_only_displays_movements_of_the_requested_document(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $warehouse = Warehouse::factory()->create();
        $hiddenWarehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $receipt = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);
        $otherReceipt = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);
        $hiddenReceipt = StockDocument::factory()->create(['warehouse_id' => $hiddenWarehouse->id]);

        foreach ([$receipt, $otherReceipt, $hiddenReceipt] as $document) {
            $this->addLine($document, UnitOfMeasurement::Piece, '1.000');
            app(PostReceipt::class)->handle($admin, $document, 1);
        }

        $movement = StockMovement::query()->where('stock_document_id', $receipt->id)->sole();
        $otherMovement = StockMovement::query()->where('stock_document_id', $otherReceipt->id)->sole();
        $hiddenMovement = StockMovement::query()->where('stock_document_id', $hiddenReceipt->id)->sole();

        $this->get(route('receipts.show', ['receiptId' => $receipt->id]))->assertOk()
            ->assertSeeHtml('data-test="receipt-movement-'.$movement->id.'"')
            ->assertDontSeeHtml('data-test="receipt-movement-'.$otherMovement->id.'"')
            ->assertDontSeeHtml('data-test="receipt-movement-'.$hiddenMovement->id.'"');

        $this->get(route('receipts.show', ['receiptId' => $hiddenReceipt->id]))->assertNotFound();
    }

    public function test_positive_stock_blocks_archive_and_deactivation_with_visible_errors(): void
    {
        $actor = $this->signIn(UserRole::Admin);
        $receipt = StockDocument::factory()->create();
        $line = $this->addLine($receipt, UnitOfMeasurement::Piece, '2.000');
        app(PostReceipt::class)->handle($actor, $receipt, 1);

        Livewire::test('pages::products.show', ['product' => $line->product])
            ->call('archiveProduct')
            ->assertHasErrors(['product'])
            ->assertSee('A product with positive stock cannot be archived.');

        Livewire::test('pages::warehouses.index')
            ->call('deactivateWarehouse', $receipt->warehouse_id)
            ->assertHasErrors(['warehouse'])
            ->assertSee('A warehouse with positive stock cannot be deactivated.');

        $this->assertTrue($line->product->refresh()->is_active);
        $this->assertTrue($receipt->warehouse->refresh()->is_active);
        $this->assertSame('2.000', InventoryBalance::query()->sole()->quantity);
    }

    public function test_product_edit_cannot_change_unit_after_first_movement(): void
    {
        $actor = $this->signIn(UserRole::Admin);
        $receipt = StockDocument::factory()->create();
        $line = $this->addLine($receipt, UnitOfMeasurement::Kilogram, '2.125');
        app(PostReceipt::class)->handle($actor, $receipt, 1);

        Livewire::test('pages::products.edit', ['product' => $line->product])
            ->set('unit', 'pcs')
            ->call('updateProduct')
            ->assertHasErrors(['unit']);

        $this->assertSame(UnitOfMeasurement::Kilogram, $line->product->refresh()->unit);
        $this->assertSame('2.125', InventoryBalance::query()->sole()->quantity);
    }

    private function addLine(StockDocument $receipt, UnitOfMeasurement $unit, string $quantity): StockDocumentLine
    {
        $product = Product::factory()->create(['unit' => $unit]);

        return StockDocumentLine::factory()->create([
            'stock_document_id' => $receipt->id,
            'product_id' => $product->id,
            'unit' => $unit,
            'quantity' => $quantity,
        ]);
    }

    private function signIn(UserRole $role): User
    {
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAsWithValidSession($actor);

        return $actor;
    }

    private function assertNoStockEffects(): void
    {
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
