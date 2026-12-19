<?php

namespace Tests\Feature\Receipts;

use App\Enums\StockDocumentStatus;
use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReceiptDraftUiTest extends TestCase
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
    public function test_permitted_actor_creates_and_reviews_two_item_receipt(UserRole $role): void
    {
        $actor = $this->signIn($role);
        $warehouse = Warehouse::factory()->create();
        $supplier = Supplier::factory()->create();
        $first = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $second = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        if ($role !== UserRole::Admin) {
            $actor->warehouses()->attach($warehouse->id);
        }

        $this->get(route('receipts.index'))->assertOk()
            ->assertSeeHtml('data-test="receipts-link"')
            ->assertSeeHtml('data-test="create-receipt"');
        $this->get(route('receipts.create'))->assertOk();

        $component = Livewire::test('pages::receipts.form')
            ->set('warehouse_id', (string) $warehouse->id)
            ->set('supplier_id', (string) $supplier->id)
            ->set('external_reference', 'DELIVERY-101')
            ->call('addLine')
            ->set('lines.0.product_id', (string) $first->id)
            ->set('lines.0.quantity', '1.125')
            ->call('addLine')
            ->set('lines.1.product_id', (string) $second->id)
            ->set('lines.1.quantity', '2')
            ->call('saveDraft')
            ->assertHasNoErrors();

        $receipt = StockDocument::query()->sole();
        $component->assertRedirect(route('receipts.show', ['receiptId' => $receipt->id]));

        $this->assertSame(StockDocumentStatus::Draft, $receipt->status);
        $this->assertSame($actor->id, $receipt->created_by);
        $this->assertSame('1.125', $receipt->lines()->where('product_id', $first->id)->sole()->quantity);
        $this->assertSame('2.000', $receipt->lines()->where('product_id', $second->id)->sole()->quantity);
        $this->assertDatabaseCount('inventory_balances', 0);

        $this->get(route('receipts.show', ['receiptId' => $receipt->id]))->assertOk()
            ->assertSee($receipt->documentNumber())
            ->assertSee('DELIVERY-101')
            ->assertSee('1.125')
            ->assertSeeHtml('data-test="edit-receipt"')
            ->assertSeeHtml('data-test="delete-receipt"');
    }

    public function test_manager_can_edit_remove_lines_and_delete_colleagues_draft(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $receipt = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);
        $creator = $receipt->created_by;
        $first = StockDocumentLine::factory()->create(['stock_document_id' => $receipt->id]);
        $second = StockDocumentLine::factory()->create(['stock_document_id' => $receipt->id]);
        $params = ['receiptId' => $receipt->id];

        $this->get(route('receipts.edit', $params))->assertOk();

        Livewire::test('pages::receipts.form', $params)
            ->assertSet('expectedVersion', 1)
            ->assertSet('lines.0.product_id', (string) $first->product_id)
            ->assertSet('lines.1.product_id', (string) $second->product_id)
            ->call('removeLine', 0)
            ->assertSet('lines.0.product_id', (string) $second->product_id)
            ->set('lines.0.quantity', '5')
            ->set('external_reference', 'UPDATED-REF')
            ->call('saveDraft')
            ->assertHasNoErrors()
            ->assertRedirect(route('receipts.show', $params));

        $this->assertSame(2, $receipt->refresh()->lock_version);
        $this->assertSame($creator, $receipt->created_by);
        $this->assertSame('UPDATED-REF', $receipt->external_reference);
        $this->assertSame($second->product_id, $receipt->lines()->sole()->product_id);
        $this->assertSame('5.000', $receipt->lines()->sole()->quantity);

        Livewire::test('pages::receipts.show', $params)
            ->assertSet('expectedVersion', 2)
            ->call('deleteDraft')
            ->assertRedirect(route('receipts.index'));

        $this->assertDatabaseCount('stock_documents', 0);
        $this->assertDatabaseCount('stock_document_lines', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_operator_can_read_but_not_edit_or_delete_colleagues_draft(): void
    {
        $actor = $this->signIn(UserRole::Operator);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $receipt = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);
        $params = ['receiptId' => $receipt->id];

        $this->get(route('receipts.show', $params))->assertOk()
            ->assertDontSeeHtml('data-test="edit-receipt"')
            ->assertDontSeeHtml('data-test="delete-receipt"');
        $this->get(route('receipts.edit', $params))->assertForbidden();

        Livewire::test('pages::receipts.show', $params)->call('deleteDraft')->assertForbidden();
        $this->assertModelExists($receipt);
    }

    public function test_directory_filters_by_scope_type_status_and_literal_reference(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $assigned = Warehouse::factory()->create();
        $hidden = Warehouse::factory()->create();
        $actor->warehouses()->attach($assigned->id);
        $draft = StockDocument::factory()->create(['warehouse_id' => $assigned->id, 'external_reference' => 'DEL%_ONE']);
        $posted = StockDocument::factory()->posted()->create(['warehouse_id' => $assigned->id, 'external_reference' => 'DELXXONE']);
        $other = StockDocument::factory()->create(['warehouse_id' => $hidden->id]);
        $issue = StockDocument::factory()->issue()->create(['warehouse_id' => $assigned->id]);

        Livewire::test('pages::receipts.index')
            ->assertSeeHtml('data-test="receipt-'.$draft->id.'"')
            ->assertSeeHtml('data-test="receipt-'.$posted->id.'"')
            ->assertDontSeeHtml('data-test="receipt-'.$other->id.'"')
            ->assertDontSeeHtml('data-test="receipt-'.$issue->id.'"')
            ->set('search', 'DEL%_')
            ->assertSeeHtml('data-test="receipt-'.$draft->id.'"')
            ->assertDontSeeHtml('data-test="receipt-'.$posted->id.'"')
            ->set('search', $posted->documentNumber())
            ->assertSeeHtml('data-test="receipt-'.$posted->id.'"')
            ->assertDontSeeHtml('data-test="receipt-'.$draft->id.'"')
            ->call('clearFilters')
            ->set('statusFilter', 'posted')
            ->assertSeeHtml('data-test="receipt-'.$posted->id.'"')
            ->assertDontSeeHtml('data-test="receipt-'.$draft->id.'"');
    }

    public function test_scoped_routes_hide_other_warehouses_and_issue_documents(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $assigned = Warehouse::factory()->create();
        $hidden = Warehouse::factory()->create();
        $actor->warehouses()->attach($assigned->id);
        $receipt = StockDocument::factory()->create(['warehouse_id' => $hidden->id]);
        $issue = StockDocument::factory()->issue()->create(['warehouse_id' => $assigned->id]);

        foreach ([$receipt, $issue] as $document) {
            $this->get(route('receipts.show', ['receiptId' => $document->id]))->assertNotFound();
            $this->get(route('receipts.edit', ['receiptId' => $document->id]))->assertNotFound();
        }

        Livewire::test('pages::receipts.form')
            ->assertSee($assigned->code)
            ->assertDontSee($hidden->code)
            ->set('warehouse_id', (string) $hidden->id)
            ->set('supplier_id', (string) Supplier::factory()->create()->id)
            ->call('saveDraft')
            ->assertForbidden();

        $this->assertDatabaseCount('stock_documents', 2);
    }

    public function test_unassigned_target_is_denied_before_catalog_lookup(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $assigned = Warehouse::factory()->create();
        $hidden = Warehouse::factory()->create();
        $actor->warehouses()->attach($assigned->id);
        $receipt = StockDocument::factory()->create(['warehouse_id' => $assigned->id]);

        Livewire::test('pages::receipts.form')
            ->set('warehouse_id', (string) $hidden->id)
            ->set('supplier_id', '999999999')
            ->call('saveDraft')
            ->assertForbidden();

        Livewire::test('pages::receipts.form', ['receiptId' => $receipt->id])
            ->set('warehouse_id', (string) $hidden->id)
            ->set('supplier_id', '999999999')
            ->call('saveDraft')
            ->assertForbidden();

        $this->assertSame($assigned->id, $receipt->refresh()->warehouse_id);
        $this->assertSame(1, $receipt->lock_version);
        $this->assertDatabaseCount('stock_documents', 1);
    }

    public function test_unassigned_eligible_user_can_read_empty_directory_but_not_create(): void
    {
        $this->signIn(UserRole::Operator);
        StockDocument::factory()->create();

        $this->get(route('receipts.index'))->assertOk()
            ->assertSee('No receipts found')
            ->assertDontSeeHtml('data-test="create-receipt"');
        $this->get(route('receipts.create'))->assertForbidden();
    }

    public function test_quantity_error_preserves_empty_inventory(): void
    {
        $this->signIn(UserRole::Admin);
        $warehouse = Warehouse::factory()->create();
        $supplier = Supplier::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);

        Livewire::test('pages::receipts.form')
            ->call('saveDraft')
            ->assertHasErrors(['warehouse_id', 'supplier_id'])
            ->set('warehouse_id', (string) $warehouse->id)
            ->set('supplier_id', (string) $supplier->id)
            ->call('addLine')
            ->set('lines.0.product_id', (string) $product->id)
            ->set('lines.0.quantity', '0.500')
            ->call('saveDraft')
            ->assertHasErrors(['lines.0.quantity']);

        $this->assertDatabaseCount('stock_documents', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_empty_draft_can_be_saved(): void
    {
        $this->signIn(UserRole::Admin);
        $warehouse = Warehouse::factory()->create();
        $supplier = Supplier::factory()->create();

        Livewire::test('pages::receipts.form')
            ->set('warehouse_id', (string) $warehouse->id)
            ->set('supplier_id', (string) $supplier->id)
            ->call('saveDraft')
            ->assertHasNoErrors();

        $this->assertSame(0, StockDocument::query()->sole()->lines()->count());
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_stale_edit_and_delete_keep_newer_document_unchanged(): void
    {
        $this->signIn(UserRole::Admin);
        $receipt = StockDocument::factory()->create();
        $params = ['receiptId' => $receipt->id];
        $edit = Livewire::test('pages::receipts.form', $params)->set('external_reference', 'STALE');
        $show = Livewire::test('pages::receipts.show', $params);

        $receipt->forceFill(['lock_version' => 2, 'external_reference' => 'NEWER'])->save();

        $edit->call('saveDraft')->assertHasErrors(['lock_version'])->assertSet('expectedVersion', 1);
        $show->call('deleteDraft')->assertHasErrors(['lock_version'])->assertSet('expectedVersion', 1);

        $this->assertSame('NEWER', $receipt->refresh()->external_reference);
        $this->assertSame(2, $receipt->lock_version);
    }

    public static function lockedProperties(): array
    {
        return [
            'form identity' => ['pages::receipts.form', 'receiptId'],
            'form version' => ['pages::receipts.form', 'expectedVersion'],
            'show identity' => ['pages::receipts.show', 'receiptId'],
            'show version' => ['pages::receipts.show', 'expectedVersion'],
        ];
    }

    #[DataProvider('lockedProperties')]
    public function test_receipt_identity_and_reviewed_version_cannot_be_changed_from_client(string $component, string $property): void
    {
        $this->signIn(UserRole::Admin);
        $receipt = StockDocument::factory()->create();
        $page = Livewire::test($component, ['receiptId' => $receipt->id]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $page->set($property, 999999);
    }

    public function test_open_pages_recheck_revoked_warehouse_assignment(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $receipt = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);
        $params = ['receiptId' => $receipt->id];

        $edit = Livewire::test('pages::receipts.form', $params);
        $show = Livewire::test('pages::receipts.show', $params);
        $actor->warehouses()->detach($warehouse->id);

        $edit->call('saveDraft')->assertNotFound();
        $show->call('deleteDraft')->assertNotFound();
        $this->assertModelExists($receipt);
    }

    public function test_open_edit_rechecks_demoted_managers_ownership(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $receipt = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);
        $edit = Livewire::test('pages::receipts.form', ['receiptId' => $receipt->id]);

        $actor->role = UserRole::Operator;
        $actor->save();
        $this->actingAsWithValidSession($actor->refresh());

        $edit->call('saveDraft')->assertForbidden();
        $this->assertSame(1, $receipt->refresh()->lock_version);
    }

    public function test_posted_receipt_uses_historical_labels_and_is_read_only(): void
    {
        $this->signIn(UserRole::Admin);
        $warehouse = Warehouse::factory()->create(['name' => 'Current warehouse label']);
        $supplier = Supplier::factory()->create(['name' => 'Current supplier label']);
        $product = Product::factory()->create(['name' => 'Current product label']);
        $receipt = StockDocument::factory()->posted()->create([
            'warehouse_id' => $warehouse->id,
            'supplier_id' => $supplier->id,
            'warehouse_name_snapshot' => 'Historical warehouse label',
            'supplier_name_snapshot' => 'Historical supplier label',
        ]);
        StockDocumentLine::factory()->create([
            'stock_document_id' => $receipt->id,
            'product_id' => $product->id,
            'product_sku_snapshot' => 'OLD-SKU',
            'product_name_snapshot' => 'Historical product label',
        ]);
        $params = ['receiptId' => $receipt->id];

        $this->get(route('receipts.show', $params))->assertOk()
            ->assertSee('Historical warehouse label')
            ->assertSee('Historical supplier label')
            ->assertSee('Historical product label')
            ->assertSee('OLD-SKU')
            ->assertDontSee('Current warehouse label')
            ->assertDontSee('Current supplier label')
            ->assertDontSee('Current product label')
            ->assertDontSeeHtml('data-test="edit-receipt"')
            ->assertDontSeeHtml('data-test="delete-receipt"');
        $this->get(route('receipts.edit', $params))->assertForbidden();
        Livewire::test('pages::receipts.show', $params)->call('deleteDraft')->assertForbidden();
    }

    public function test_changed_product_unit_requires_review_before_saving_draft(): void
    {
        $this->signIn(UserRole::Admin);
        $receipt = StockDocument::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        StockDocumentLine::factory()->create([
            'stock_document_id' => $receipt->id,
            'product_id' => $product->id,
            'unit' => UnitOfMeasurement::Piece,
            'quantity' => '2.000',
        ]);

        Livewire::test('pages::receipts.form', ['receiptId' => $receipt->id])
            ->assertSet('lines.0.quantity', '')
            ->assertSee('Previous quantity: 2.000 pcs')
            ->call('saveDraft')
            ->assertHasErrors(['lines.0.quantity'])
            ->set('lines.0.quantity', '1.250')
            ->call('saveDraft')
            ->assertHasNoErrors();

        $this->assertSame('1.250', $receipt->lines()->sole()->quantity);
        $this->assertSame(UnitOfMeasurement::Kilogram, $receipt->lines()->sole()->unit);
    }

    public function test_product_picker_is_bounded_and_keeps_selected_items_when_searching(): void
    {
        $this->signIn(UserRole::Admin);

        Warehouse::factory()->create();

        foreach (range(1, 51) as $number) {
            Product::factory()->create(['sku' => sprintf('PICK-%03d', $number)]);
        }
        $first = Product::query()->where('sku', 'PICK-001')->sole();

        Livewire::test('pages::receipts.form')
            ->assertStatus(200)
            ->call('addLine')
            ->assertStatus(200)
            ->assertSee('PICK-001')
            ->assertDontSee('PICK-051')
            ->set('lines.0.product_id', (string) $first->id)
            ->assertStatus(200)
            ->set('productSearch', 'pick-051')
            ->assertStatus(200)
            ->assertSee('PICK-001')
            ->assertSee('PICK-051')
            ->assertDontSee('PICK-002');
    }

    private function signIn(UserRole $role): User
    {
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAsWithValidSession($actor);

        return $actor;
    }
}
