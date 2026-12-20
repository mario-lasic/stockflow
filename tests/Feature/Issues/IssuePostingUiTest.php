<?php

namespace Tests\Feature\Issues;

use App\Actions\Issues\PostIssue;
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

class IssuePostingUiTest extends TestCase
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
    public function test_permitted_actor_posts_colleagues_issue_and_reviews_exact_movements(UserRole $role): void
    {
        $actor = $this->signIn($role);
        $warehouse = Warehouse::factory()->create();
        if ($role !== UserRole::Admin) {
            $actor->warehouses()->attach($warehouse->id);
        }

        $issue = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $this->assertNotSame($actor->id, $issue->created_by);
        $first = $this->addLine($issue, UnitOfMeasurement::Kilogram, '1.125');
        $second = $this->addLine($issue, UnitOfMeasurement::Piece, '2.000');
        $this->receive($issue, $first, '5.125');
        $this->receive($issue, $second, '5.000');
        $params = ['issueId' => $issue->id];

        $page = Livewire::test('pages::issues.show', $params)
            ->assertSet('expectedVersion', 1)
            ->assertSeeHtml('data-test="post-issue"')
            ->assertDontSeeHtml('data-test="issue-stock-movements"');

        if ($role === UserRole::Operator) {
            $page->assertDontSeeHtml('data-test="edit-issue"')
                ->assertDontSeeHtml('data-test="delete-issue"');
        }

        $page->call('postIssue')
            ->assertHasNoErrors()
            ->assertRedirect(route('issues.show', $params));

        $this->assertSame(StockDocumentStatus::Posted, $issue->refresh()->status);
        $this->assertSame(2, $issue->lock_version);
        $this->assertSame($actor->id, $issue->posted_by);
        $this->assertDatabaseCount('inventory_balances', 2);
        $this->assertDatabaseCount('stock_movements', 4);

        foreach ([$first, $second] as $line) {
            $balance = InventoryBalance::query()
                ->where('warehouse_id', $warehouse->id)
                ->where('product_id', $line->product_id)
                ->sole();
            $movement = StockMovement::query()
                ->where('stock_document_line_id', $line->id)
                ->sole();

            $this->assertSame($line->id === $first->id ? '4.000' : '3.000', $balance->quantity);
            $this->assertSame('-'.$line->quantity, $movement->quantity_delta);
            $this->assertSame($actor->id, $movement->actor_id);
        }

        $historicalName = $first->product->name;
        $first->product->forceFill(['name' => 'Renamed after posting'])->save();

        $this->get(route('issues.show', $params))->assertOk()
            ->assertSeeHtml('data-test="issue-stock-movements"')
            ->assertSee('-1.125')
            ->assertSee('-2.000')
            ->assertSee($historicalName)
            ->assertDontSee('Renamed after posting')
            ->assertDontSeeHtml('data-test="post-issue"')
            ->assertDontSeeHtml('data-test="edit-issue"')
            ->assertDontSeeHtml('data-test="delete-issue"');

        $this->get(route('issues.edit', $params))->assertForbidden();
    }

    public function test_repeated_direct_post_reports_conflict_without_duplicate_stock(): void
    {
        $actor = $this->signIn(UserRole::Admin);
        $issue = StockDocument::factory()->issue()->create();
        $line = $this->addLine($issue, UnitOfMeasurement::Kilogram, '1.125');
        $this->receive($issue, $line, '2.125');

        app(PostIssue::class)->handle($actor, $issue, 1);

        Livewire::test('pages::issues.show', ['issueId' => $issue->id])
            ->assertDontSeeHtml('data-test="post-issue"')
            ->call('postIssue')
            ->assertHasErrors(['document'])
            ->assertSee('This document has already been posted.');

        $this->assertSame(2, $issue->refresh()->lock_version);
        $this->assertSame('1.000', InventoryBalance::query()->sole()->quantity);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_stale_review_requires_reload_before_posting(): void
    {
        $this->signIn(UserRole::Admin);
        $issue = StockDocument::factory()->issue()->create();
        $this->addLine($issue, UnitOfMeasurement::Piece, '2.000');
        $page = Livewire::test('pages::issues.show', ['issueId' => $issue->id])
            ->assertSet('expectedVersion', 1);

        $issue->forceFill(['lock_version' => 2, 'external_reference' => 'NEWER'])->save();

        $page->call('postIssue')
            ->assertHasErrors(['lock_version'])
            ->assertSee('Reload issue')
            ->assertSet('expectedVersion', 1);

        $this->assertSame(2, $issue->refresh()->lock_version);
        $this->assertSame('NEWER', $issue->external_reference);
        $this->assertSame(StockDocumentStatus::Draft, $issue->status);
        $this->assertNoStockEffects();
    }

    public function test_empty_draft_displays_posting_error(): void
    {
        $this->signIn(UserRole::Admin);
        $issue = StockDocument::factory()->issue()->create();

        Livewire::test('pages::issues.show', ['issueId' => $issue->id])
            ->call('postIssue')
            ->assertHasErrors(['lines'])
            ->assertSee('A document without lines cannot be posted.')
            ->assertSeeHtml('data-test="edit-issue"');

        $this->assertSame(StockDocumentStatus::Draft, $issue->refresh()->status);
        $this->assertNoStockEffects();
    }

    public function test_insufficient_second_line_displays_exact_shortage_and_rolls_back_everything(): void
    {
        $this->signIn(UserRole::Admin);
        $issue = StockDocument::factory()->issue()->create();
        $first = $this->addLine($issue, UnitOfMeasurement::Kilogram, '1.125');
        $second = $this->addLine($issue, UnitOfMeasurement::Piece, '2.000');
        $this->receive($issue, $first, '5.125');
        $this->receive($issue, $second, '1.000');

        Livewire::test('pages::issues.show', ['issueId' => $issue->id])
            ->call('postIssue')
            ->assertHasErrors(['lines.1.quantity'])
            ->assertSee('Insufficient stock. Available: 1.000 pcs. Requested: 2.000 pcs.')
            ->assertSee($second->product->sku)
            ->assertSeeHtml('data-test="issue-action-errors"')
            ->assertSeeHtml('data-test="edit-issue"');

        $this->assertSame(StockDocumentStatus::Draft, $issue->refresh()->status);
        $this->assertSame(1, $issue->lock_version);
        $this->assertSame('5.125', InventoryBalance::query()->where('product_id', $first->product_id)->sole()->quantity);
        $this->assertSame('1.000', InventoryBalance::query()->where('product_id', $second->product_id)->sole()->quantity);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertSame(0, StockMovement::query()->where('stock_document_id', $issue->id)->count());
    }

    public function test_missing_balance_displays_zero_availability_without_creating_stock(): void
    {
        $this->signIn(UserRole::Admin);
        $issue = StockDocument::factory()->issue()->create();
        $this->addLine($issue, UnitOfMeasurement::Kilogram, '0.125');

        Livewire::test('pages::issues.show', ['issueId' => $issue->id])
            ->call('postIssue')
            ->assertHasErrors(['lines.0.quantity'])
            ->assertSee('Insufficient stock. Available: 0.000 kg. Requested: 0.125 kg.');

        $this->assertSame(StockDocumentStatus::Draft, $issue->refresh()->status);
        $this->assertNoStockEffects();
    }

    public function test_operator_loses_posting_access_when_assignment_is_revoked(): void
    {
        $actor = $this->signIn(UserRole::Operator);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $issue = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $this->addLine($issue, UnitOfMeasurement::Piece, '1.000');

        $page = Livewire::test('pages::issues.show', ['issueId' => $issue->id]);
        $actor->warehouses()->detach($warehouse->id);

        $page->call('postIssue')->assertNotFound();
        $this->assertSame(StockDocumentStatus::Draft, $issue->refresh()->status);
        $this->assertNoStockEffects();
    }

    public function test_issue_detail_only_displays_movements_of_the_requested_document(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $warehouse = Warehouse::factory()->create();
        $hiddenWarehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $issue = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $otherIssue = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $hiddenIssue = StockDocument::factory()->issue()->create(['warehouse_id' => $hiddenWarehouse->id]);

        foreach ([$issue, $otherIssue, $hiddenIssue] as $document) {
            $line = $this->addLine($document, UnitOfMeasurement::Piece, '1.000');
            $this->receive($document, $line, '2.000');
            app(PostIssue::class)->handle($admin, $document, 1);
        }

        $movement = StockMovement::query()->where('stock_document_id', $issue->id)->sole();
        $otherMovement = StockMovement::query()->where('stock_document_id', $otherIssue->id)->sole();
        $hiddenMovement = StockMovement::query()->where('stock_document_id', $hiddenIssue->id)->sole();

        $this->get(route('issues.show', ['issueId' => $issue->id]))->assertOk()
            ->assertSeeHtml('data-test="issue-movement-'.$movement->id.'"')
            ->assertDontSeeHtml('data-test="issue-movement-'.$otherMovement->id.'"')
            ->assertDontSeeHtml('data-test="issue-movement-'.$hiddenMovement->id.'"');

        $this->get(route('issues.show', ['issueId' => $hiddenIssue->id]))->assertNotFound();
    }

    private function receive(StockDocument $issue, StockDocumentLine $line, string $quantity): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $receipt = StockDocument::factory()->receipt()->create(['warehouse_id' => $issue->warehouse_id]);
        StockDocumentLine::factory()->create([
            'stock_document_id' => $receipt->id,
            'product_id' => $line->product_id,
            'unit' => $line->unit,
            'quantity' => $quantity,
        ]);

        app(PostReceipt::class)->handle($admin, $receipt, 1);
    }

    private function addLine(StockDocument $issue, UnitOfMeasurement $unit, string $quantity): StockDocumentLine
    {
        $product = Product::factory()->create(['unit' => $unit]);

        return StockDocumentLine::factory()->create([
            'stock_document_id' => $issue->id,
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
