<?php

namespace Tests\Feature\Documents;

use App\Actions\Documents\ReverseStockDocument;
use App\Actions\Issues\PostIssue;
use App\Actions\Receipts\PostReceipt;
use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementType;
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

class ReversalUiTest extends TestCase
{
    use RefreshDatabase;

    public static function permittedRolesAndTypes(): array
    {
        return [
            'administrator receipt' => [UserRole::Admin, StockDocumentType::Receipt],
            'manager receipt' => [UserRole::Manager, StockDocumentType::Receipt],
            'administrator issue' => [UserRole::Admin, StockDocumentType::Issue],
            'manager issue' => [UserRole::Manager, StockDocumentType::Issue],
        ];
    }

    #[DataProvider('permittedRolesAndTypes')]
    public function test_permitted_actor_reverses_and_reviews_both_movement_directions(UserRole $role, StockDocumentType $type): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $actor = User::factory()->create(['role' => $role]);
        $warehouse = Warehouse::factory()->create();
        if ($role === UserRole::Manager) {
            $actor->warehouses()->attach($warehouse->id);
        }
        $this->actingAsWithValidSession($actor);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        if ($type === StockDocumentType::Issue) {
            $this->postDocumentForReversalUi($admin, StockDocumentType::Receipt, $warehouse, $product, '5.125');
        }
        $document = $this->postDocumentForReversalUi($admin, $type, $warehouse, $product, '1.125');
        $kind = $type->value;
        $params = [$kind.'Id' => $document->id];
        $original = StockMovement::query()->where('stock_document_id', $document->id)->sole();

        Livewire::test('pages::'.$kind.'s.show', $params)
            ->assertSet('expectedVersion', 2)
            ->assertSeeHtml('data-test="reversal-form"')
            ->assertSeeHtml('data-test="reverse-document"')
            ->assertDontSeeHtml('data-test="document-reversal-details"')
            ->set('reversalReason', 'Correct quantity entered')
            ->call('reverseDocument')
            ->assertHasNoErrors()
            ->assertRedirect(route($kind.'s.show', $params));

        $this->assertSame(StockDocumentStatus::Reversed, $document->refresh()->status);
        $this->assertSame(3, $document->lock_version);
        $reversal = $document->reversal()->sole();
        $this->assertSame($actor->id, $reversal->actor_id);
        $inverse = $reversal->movements()->sole();
        $this->assertSame(StockMovementType::Reversal, $inverse->type);
        $this->assertSame($original->id, $inverse->reverses_movement_id);
        $this->assertSame($type === StockDocumentType::Receipt ? '0.000' : '5.125', InventoryBalance::query()->sole()->quantity);

        $this->get(route($kind.'s.show', $params))->assertOk()
            ->assertSeeHtml('data-test="document-reversal-details"')
            ->assertSee('Correct quantity entered')
            ->assertSee('Reversal record #'.$reversal->id)
            ->assertSee($actor->name)
            ->assertSee('+1.125')
            ->assertSee('-1.125')
            ->assertSeeHtml('data-test="'.$kind.'-movement-'.$original->id.'"')
            ->assertSeeHtml('data-test="'.$kind.'-movement-'.$inverse->id.'"')
            ->assertSeeHtml('data-test="original-movement-link-'.$inverse->id.'"')
            ->assertSeeHtml('data-test="compensation-movement-link-'.$original->id.'"')
            ->assertDontSeeHtml('data-test="reverse-document"')
            ->assertDontSeeHtml('data-test="post-'.$kind.'"')
            ->assertDontSeeHtml('data-test="edit-'.$kind.'"')
            ->assertDontSeeHtml('data-test="delete-'.$kind.'"');
    }

    public function test_blank_reason_and_insufficient_stock_are_reported_without_reversing_receipt(): void
    {
        $actor = $this->signInForReversalUi(UserRole::Admin);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $receipt = $this->postDocumentForReversalUi($actor, StockDocumentType::Receipt, $warehouse, $product, '8.000');
        $this->postDocumentForReversalUi($actor, StockDocumentType::Issue, $warehouse, $product, '6.000');

        Livewire::test('pages::receipts.show', ['receiptId' => $receipt->id])
            ->call('reverseDocument')
            ->assertHasErrors(['reason'])
            ->assertSee('A reversal requires a non-blank reason')
            ->set('reversalReason', 'Correction')
            ->call('reverseDocument')
            ->assertHasErrors(['lines.0.quantity'])
            ->assertSee('Insufficient stock to reverse this receipt')
            ->assertSee('2.000 pcs')
            ->assertSee('8.000 pcs')
            ->assertSeeHtml('data-test="reverse-document"');

        $this->assertSame(StockDocumentStatus::Posted, $receipt->refresh()->status);
        $this->assertSame('2.000', InventoryBalance::query()->sole()->quantity);
        $this->assertDatabaseCount('stock_document_reversals', 0);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_stale_review_and_repeated_direct_call_cannot_compensate_twice(): void
    {
        $actor = $this->signInForReversalUi(UserRole::Admin);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create();
        $receipt = $this->postDocumentForReversalUi($actor, StockDocumentType::Receipt, $warehouse, $product, '2.000');
        $page = Livewire::test('pages::receipts.show', ['receiptId' => $receipt->id])
            ->assertSet('expectedVersion', 2);

        $receipt->forceFill(['lock_version' => 3])->save();

        $page->set('reversalReason', 'Correction')
            ->call('reverseDocument')
            ->assertHasErrors(['lock_version'])
            ->assertSee('Reload receipt');

        $this->assertDatabaseCount('stock_document_reversals', 0);
        app(ReverseStockDocument::class)->handle($actor, $receipt, 3, 'Correction from another tab');

        $page->call('reverseDocument')
            ->assertHasErrors(['document'])
            ->assertSee('This document has already been reversed.')
            ->assertDontSeeHtml('data-test="reverse-document"');

        $this->assertSame(4, $receipt->refresh()->lock_version);
        $this->assertSame('0.000', InventoryBalance::query()->sole()->quantity);
        $this->assertDatabaseCount('stock_document_reversals', 1);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_operator_can_review_reversal_but_cannot_invoke_it(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $actor = $this->signInForReversalUi(UserRole::Operator);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $product = Product::factory()->create();
        $receipt = $this->postDocumentForReversalUi($admin, StockDocumentType::Receipt, $warehouse, $product, '2.000');
        $params = ['receiptId' => $receipt->id];

        $this->get(route('receipts.show', $params))->assertOk()->assertDontSeeHtml('data-test="reverse-document"');

        Livewire::test('pages::receipts.show', $params)
            ->set('reversalReason', 'Unauthorized correction')
            ->call('reverseDocument')
            ->assertForbidden();

        $this->assertSame(StockDocumentStatus::Posted, $receipt->refresh()->status);
        $this->assertDatabaseCount('stock_document_reversals', 0);
        app(ReverseStockDocument::class)->handle($admin, $receipt, 2, 'Authorized correction');

        $this->get(route('receipts.show', $params))->assertOk()
            ->assertSee('Authorized correction')
            ->assertSeeHtml('data-test="document-reversal-details"')
            ->assertDontSeeHtml('data-test="reverse-document"');
    }

    public function test_revoked_manager_cannot_submit_open_reversal_page(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $actor = $this->signInForReversalUi(UserRole::Manager);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $product = Product::factory()->create();
        $receipt = $this->postDocumentForReversalUi($admin, StockDocumentType::Receipt, $warehouse, $product, '2.000');

        $page = Livewire::test('pages::receipts.show', ['receiptId' => $receipt->id])
            ->assertSeeHtml('data-test="reverse-document"')
            ->set('reversalReason', 'Correction');

        $actor->warehouses()->detach($warehouse->id);

        $page->call('reverseDocument')->assertNotFound();
        $this->assertSame(StockDocumentStatus::Posted, $receipt->refresh()->status);
        $this->assertDatabaseCount('stock_document_reversals', 0);
    }

    public function test_reversal_evidence_is_scoped_to_the_requested_document_and_warehouse(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $actor = $this->signInForReversalUi(UserRole::Manager);
        $warehouse = Warehouse::factory()->create();
        $hiddenWarehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $product = Product::factory()->create();
        $visible = $this->postDocumentForReversalUi($admin, StockDocumentType::Receipt, $warehouse, $product, '2.000');
        $hidden = $this->postDocumentForReversalUi($admin, StockDocumentType::Receipt, $hiddenWarehouse, $product, '3.000');
        app(ReverseStockDocument::class)->handle($admin, $visible, 2, 'Visible correction');
        app(ReverseStockDocument::class)->handle($admin, $hidden, 2, 'Private correction');
        $hiddenMovementId = $hidden->reversal()->sole()->movements()->sole()->id;

        $this->get(route('receipts.show', ['receiptId' => $hidden->id]))->assertNotFound();
        $this->get(route('receipts.show', ['receiptId' => $visible->id]))->assertOk()
            ->assertSee('Visible correction')
            ->assertDontSee('Private correction')
            ->assertDontSeeHtml('data-test="receipt-movement-'.$hiddenMovementId.'"');
    }

    public function test_draft_does_not_offer_reversal_and_forged_action_fails(): void
    {
        $actor = $this->signInForReversalUi(UserRole::Admin);
        $document = StockDocument::factory()->issue()->create(['created_by' => $actor->id]);

        Livewire::test('pages::issues.show', ['issueId' => $document->id])
            ->assertDontSeeHtml('data-test="reverse-document"')
            ->set('reversalReason', 'Correction')
            ->call('reverseDocument')
            ->assertHasErrors(['document'])
            ->assertSee('Only posted documents can be reversed.');

        $this->assertSame(StockDocumentStatus::Draft, $document->refresh()->status);
        $this->assertDatabaseCount('stock_document_reversals', 0);
    }

    private function postDocumentForReversalUi(
        User $actor,
        StockDocumentType $type,
        Warehouse $warehouse,
        Product $product,
        string $quantity,
    ): StockDocument {
        $document = StockDocument::factory()->create(['type' => $type, 'warehouse_id' => $warehouse->id]);
        StockDocumentLine::factory()->create([
            'stock_document_id' => $document->id,
            'product_id' => $product->id,
            'unit' => $product->unit,
            'quantity' => $quantity,
        ]);

        return $type === StockDocumentType::Receipt
            ? app(PostReceipt::class)->handle($actor, $document, 1)
            : app(PostIssue::class)->handle($actor, $document, 1);
    }

    private function signInForReversalUi(UserRole $role): User
    {
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAsWithValidSession($actor);

        return $actor;
    }
}
