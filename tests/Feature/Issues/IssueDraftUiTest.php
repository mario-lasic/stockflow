<?php

namespace Tests\Feature\Issues;

use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IssueDraftUiTest extends TestCase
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
    public function test_permitted_actor_creates_and_reviews_two_item_issue(UserRole $role): void
    {
        $actor = $this->signIn($role);
        $warehouse = Warehouse::factory()->create();
        $first = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $second = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        if ($role !== UserRole::Admin) {
            $actor->warehouses()->attach($warehouse->id);
        }

        $this->get(route('issues.index'))->assertOk()
            ->assertSeeHtml('data-test="issues-link"')
            ->assertSeeHtml('data-test="create-issue"');
        $this->get(route('issues.create'))->assertOk();

        $component = Livewire::test('pages::issues.form')
            ->set('warehouse_id', (string) $warehouse->id)
            ->set('reason', 'Internal consumption')
            ->set('external_reference', 'REQ-101')
            ->call('addLine')
            ->set('lines.0.product_id', (string) $first->id)
            ->set('lines.0.quantity', '1.125')
            ->call('addLine')
            ->set('lines.1.product_id', (string) $second->id)
            ->set('lines.1.quantity', '2')
            ->call('saveDraft')
            ->assertHasNoErrors();

        $issue = StockDocument::query()->sole();
        $component->assertRedirect(route('issues.show', ['issueId' => $issue->id]));

        $this->assertSame(StockDocumentStatus::Draft, $issue->status);
        $this->assertSame(StockDocumentType::Issue, $issue->type);
        $this->assertSame('Internal consumption', $issue->reason);
        $this->assertNull($issue->supplier_id);
        $this->assertSame($actor->id, $issue->created_by);
        $this->assertSame('1.125', $issue->lines()->where('product_id', $first->id)->sole()->quantity);
        $this->assertSame('2.000', $issue->lines()->where('product_id', $second->id)->sole()->quantity);
        $this->assertDatabaseCount('inventory_balances', 0);

        $this->get(route('issues.show', ['issueId' => $issue->id]))->assertOk()
            ->assertSee($issue->documentNumber())
            ->assertSee('REQ-101')
            ->assertSee('Internal consumption')
            ->assertSee('1.125')
            ->assertSeeHtml('data-test="edit-issue"')
            ->assertSeeHtml('data-test="delete-issue"');
    }

    public function test_manager_can_edit_remove_lines_and_delete_colleagues_draft(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $issue = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $creator = $issue->created_by;
        $first = StockDocumentLine::factory()->create(['stock_document_id' => $issue->id]);
        $second = StockDocumentLine::factory()->create(['stock_document_id' => $issue->id]);
        $params = ['issueId' => $issue->id];

        $this->get(route('issues.edit', $params))->assertOk();

        Livewire::test('pages::issues.form', $params)
            ->assertSet('expectedVersion', 1)
            ->assertSet('lines.0.product_id', (string) $first->product_id)
            ->assertSet('lines.1.product_id', (string) $second->product_id)
            ->call('removeLine', 0)
            ->assertSet('lines.0.product_id', (string) $second->product_id)
            ->set('lines.0.quantity', '5')
            ->set('external_reference', 'UPDATED-REF')
            ->set('reason', 'Updated reason')
            ->call('saveDraft')
            ->assertHasNoErrors()
            ->assertRedirect(route('issues.show', $params));

        $this->assertSame(2, $issue->refresh()->lock_version);
        $this->assertSame($creator, $issue->created_by);
        $this->assertSame('UPDATED-REF', $issue->external_reference);
        $this->assertSame('Updated reason', $issue->reason);
        $this->assertSame($second->product_id, $issue->lines()->sole()->product_id);
        $this->assertSame('5.000', $issue->lines()->sole()->quantity);

        Livewire::test('pages::issues.show', $params)
            ->assertSet('expectedVersion', 2)
            ->call('deleteDraft')
            ->assertRedirect(route('issues.index'));

        $this->assertDatabaseCount('stock_documents', 0);
        $this->assertDatabaseCount('stock_document_lines', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_operator_can_read_but_not_edit_or_delete_colleagues_draft(): void
    {
        $actor = $this->signIn(UserRole::Operator);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $issue = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $params = ['issueId' => $issue->id];

        $this->get(route('issues.show', $params))->assertOk()
            ->assertDontSeeHtml('data-test="edit-issue"')
            ->assertDontSeeHtml('data-test="delete-issue"');
        $this->get(route('issues.edit', $params))->assertForbidden();

        Livewire::test('pages::issues.show', $params)->call('deleteDraft')->assertForbidden();
        $this->assertModelExists($issue);
    }

    public function test_directory_filters_by_scope_type_status_and_literal_reference(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $assigned = Warehouse::factory()->create();
        $hidden = Warehouse::factory()->create();
        $actor->warehouses()->attach($assigned->id);
        $draft = StockDocument::factory()->issue()->create(['warehouse_id' => $assigned->id, 'external_reference' => 'REQ%_ONE', 'reason' => 'Production materials']);
        $posted = StockDocument::factory()->issue()->posted()->create(['warehouse_id' => $assigned->id, 'external_reference' => 'REQXXONE', 'reason' => 'Internal consumption']);
        $other = StockDocument::factory()->issue()->create(['warehouse_id' => $hidden->id]);
        $receipt = StockDocument::factory()->receipt()->create(['warehouse_id' => $assigned->id]);

        Livewire::test('pages::issues.index')
            ->assertSeeHtml('data-test="issue-'.$draft->id.'"')
            ->assertSeeHtml('data-test="issue-'.$posted->id.'"')
            ->assertDontSeeHtml('data-test="issue-'.$other->id.'"')
            ->assertDontSeeHtml('data-test="issue-'.$receipt->id.'"')
            ->set('search', 'REQ%_')
            ->assertSeeHtml('data-test="issue-'.$draft->id.'"')
            ->assertDontSeeHtml('data-test="issue-'.$posted->id.'"')
            ->set('search', 'production materials')
            ->assertSeeHtml('data-test="issue-'.$draft->id.'"')
            ->assertDontSeeHtml('data-test="issue-'.$posted->id.'"')
            ->set('search', $posted->documentNumber())
            ->assertSeeHtml('data-test="issue-'.$posted->id.'"')
            ->assertDontSeeHtml('data-test="issue-'.$draft->id.'"')
            ->call('clearFilters')
            ->set('statusFilter', 'posted')
            ->assertSeeHtml('data-test="issue-'.$posted->id.'"')
            ->assertDontSeeHtml('data-test="issue-'.$draft->id.'"');
    }

    public function test_scoped_routes_hide_other_warehouses_and_receipt_documents(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $assigned = Warehouse::factory()->create();
        $hidden = Warehouse::factory()->create();
        $actor->warehouses()->attach($assigned->id);
        $issue = StockDocument::factory()->issue()->create(['warehouse_id' => $hidden->id]);
        $receipt = StockDocument::factory()->receipt()->create(['warehouse_id' => $assigned->id]);

        foreach ([$issue, $receipt] as $document) {
            $this->get(route('issues.show', ['issueId' => $document->id]))->assertNotFound();
            $this->get(route('issues.edit', ['issueId' => $document->id]))->assertNotFound();
        }

        Livewire::test('pages::issues.form')
            ->assertSee($assigned->code)
            ->assertDontSee($hidden->code)
            ->set('warehouse_id', (string) $hidden->id)
            ->set('reason', 'Internal consumption')
            ->call('saveDraft')
            ->assertForbidden();

        $this->assertDatabaseCount('stock_documents', 2);
    }

    public function test_unassigned_target_is_denied_before_reason_validation(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $assigned = Warehouse::factory()->create();
        $hidden = Warehouse::factory()->create();
        $actor->warehouses()->attach($assigned->id);
        $issue = StockDocument::factory()->issue()->create(['warehouse_id' => $assigned->id]);

        Livewire::test('pages::issues.form')
            ->set('warehouse_id', (string) $hidden->id)
            ->set('reason', '')
            ->call('saveDraft')
            ->assertForbidden();

        Livewire::test('pages::issues.form', ['issueId' => $issue->id])
            ->set('warehouse_id', (string) $hidden->id)
            ->set('reason', '')
            ->call('saveDraft')
            ->assertForbidden();

        $this->assertSame($assigned->id, $issue->refresh()->warehouse_id);
        $this->assertSame(1, $issue->lock_version);
        $this->assertDatabaseCount('stock_documents', 1);
    }

    public function test_unassigned_eligible_user_can_read_empty_directory_but_not_create(): void
    {
        $this->signIn(UserRole::Operator);
        StockDocument::factory()->issue()->create();

        $this->get(route('issues.index'))->assertOk()
            ->assertSee('No issues found')
            ->assertDontSeeHtml('data-test="create-issue"');
        $this->get(route('issues.create'))->assertForbidden();
    }

    public function test_quantity_error_preserves_empty_inventory(): void
    {
        $this->signIn(UserRole::Admin);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);

        Livewire::test('pages::issues.form')
            ->call('saveDraft')
            ->assertHasErrors(['warehouse_id'])
            ->set('warehouse_id', (string) $warehouse->id)
            ->set('reason', 'Internal consumption')
            ->call('addLine')
            ->set('lines.0.product_id', (string) $product->id)
            ->set('lines.0.quantity', '0.500')
            ->call('saveDraft')
            ->assertHasErrors(['lines.0.quantity']);

        $this->assertDatabaseCount('stock_documents', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_reason_is_required_and_validation_does_not_save_a_draft(): void
    {
        $this->signIn(UserRole::Admin);
        $warehouse = Warehouse::factory()->create();

        Livewire::test('pages::issues.form')
            ->set('warehouse_id', (string) $warehouse->id)
            ->set('reason', '   ')
            ->call('saveDraft')
            ->assertHasErrors(['reason'])
            ->set('reason', str_repeat('x', 1001))
            ->call('saveDraft')
            ->assertHasErrors(['reason']);

        $this->assertDatabaseCount('stock_documents', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_empty_draft_can_be_saved(): void
    {
        $this->signIn(UserRole::Admin);
        $warehouse = Warehouse::factory()->create();

        Livewire::test('pages::issues.form')
            ->set('warehouse_id', (string) $warehouse->id)
            ->set('reason', 'Internal consumption')
            ->call('saveDraft')
            ->assertHasNoErrors();

        $this->assertSame(0, StockDocument::query()->sole()->lines()->count());
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_stale_edit_and_delete_keep_newer_document_unchanged(): void
    {
        $this->signIn(UserRole::Admin);
        $issue = StockDocument::factory()->issue()->create();
        $params = ['issueId' => $issue->id];
        $edit = Livewire::test('pages::issues.form', $params)->set('external_reference', 'STALE');
        $show = Livewire::test('pages::issues.show', $params);

        $issue->forceFill(['lock_version' => 2, 'external_reference' => 'NEWER'])->save();

        $edit->call('saveDraft')->assertHasErrors(['lock_version'])->assertSet('expectedVersion', 1);
        $show->call('deleteDraft')->assertHasErrors(['lock_version'])->assertSet('expectedVersion', 1);

        $this->assertSame('NEWER', $issue->refresh()->external_reference);
        $this->assertSame(2, $issue->lock_version);
    }

    public static function lockedProperties(): array
    {
        return [
            'form identity' => ['pages::issues.form', 'issueId'],
            'form version' => ['pages::issues.form', 'expectedVersion'],
            'show identity' => ['pages::issues.show', 'issueId'],
            'show version' => ['pages::issues.show', 'expectedVersion'],
        ];
    }

    #[DataProvider('lockedProperties')]
    public function test_issue_identity_and_reviewed_version_cannot_be_changed_from_client(string $component, string $property): void
    {
        $this->signIn(UserRole::Admin);
        $issue = StockDocument::factory()->issue()->create();
        $page = Livewire::test($component, ['issueId' => $issue->id]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $page->set($property, 999999);
    }

    public function test_open_pages_recheck_revoked_warehouse_assignment(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $issue = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $params = ['issueId' => $issue->id];

        $edit = Livewire::test('pages::issues.form', $params);
        $show = Livewire::test('pages::issues.show', $params);
        $actor->warehouses()->detach($warehouse->id);

        $edit->call('saveDraft')->assertNotFound();
        $show->call('deleteDraft')->assertNotFound();
        $this->assertModelExists($issue);
    }

    public function test_open_edit_rechecks_demoted_managers_ownership(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $issue = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $edit = Livewire::test('pages::issues.form', ['issueId' => $issue->id]);

        $actor->role = UserRole::Operator;
        $actor->save();
        $this->actingAsWithValidSession($actor->refresh());

        $edit->call('saveDraft')->assertForbidden();
        $this->assertSame(1, $issue->refresh()->lock_version);
    }

    public function test_posted_issue_uses_historical_labels_and_is_read_only(): void
    {
        $this->signIn(UserRole::Admin);
        $warehouse = Warehouse::factory()->create(['name' => 'Current warehouse label']);
        $product = Product::factory()->create(['name' => 'Current product label']);
        $issue = StockDocument::factory()->issue()->posted()->create([
            'warehouse_id' => $warehouse->id,
            'warehouse_name_snapshot' => 'Historical warehouse label',
        ]);
        StockDocumentLine::factory()->create([
            'stock_document_id' => $issue->id,
            'product_id' => $product->id,
            'product_sku_snapshot' => 'OLD-SKU',
            'product_name_snapshot' => 'Historical product label',
        ]);
        $params = ['issueId' => $issue->id];

        $this->get(route('issues.show', $params))->assertOk()
            ->assertSee('Historical warehouse label')
            ->assertSee('Historical product label')
            ->assertSee('OLD-SKU')
            ->assertDontSee('Current warehouse label')
            ->assertDontSee('Current product label')
            ->assertDontSeeHtml('data-test="edit-issue"')
            ->assertDontSeeHtml('data-test="delete-issue"');
        $this->get(route('issues.edit', $params))->assertForbidden();
        Livewire::test('pages::issues.show', $params)->call('deleteDraft')->assertForbidden();
    }

    public function test_changed_product_unit_requires_review_before_saving_draft(): void
    {
        $this->signIn(UserRole::Admin);
        $issue = StockDocument::factory()->issue()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        StockDocumentLine::factory()->create([
            'stock_document_id' => $issue->id,
            'product_id' => $product->id,
            'unit' => UnitOfMeasurement::Piece,
            'quantity' => '2.000',
        ]);

        Livewire::test('pages::issues.form', ['issueId' => $issue->id])
            ->assertSet('lines.0.quantity', '')
            ->assertSee('Previous quantity: 2.000 pcs')
            ->call('saveDraft')
            ->assertHasErrors(['lines.0.quantity'])
            ->set('lines.0.quantity', '1.250')
            ->call('saveDraft')
            ->assertHasNoErrors();

        $this->assertSame('1.250', $issue->lines()->sole()->quantity);
        $this->assertSame(UnitOfMeasurement::Kilogram, $issue->lines()->sole()->unit);
    }

    public function test_product_picker_is_bounded_and_keeps_selected_items_when_searching(): void
    {
        $this->signIn(UserRole::Admin);

        Warehouse::factory()->create();

        foreach (range(1, 51) as $number) {
            Product::factory()->create(['sku' => sprintf('PICK-%03d', $number)]);
        }
        $first = Product::query()->where('sku', 'PICK-001')->sole();

        Livewire::test('pages::issues.form')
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
