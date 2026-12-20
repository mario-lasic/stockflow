<?php

declare(strict_types=1);

namespace Tests\Feature\Portfolio;

use App\Enums\StockDocumentStatus;
use App\Enums\UserRole;
use App\Models\StockDocument;
use App\Models\User;
use App\Queries\Inventory\GetInventoryOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PortfolioDemoTest extends TestCase
{
    use RefreshDatabase;

    private const string PASSWORD_PROMPT = 'Choose a local demo password (12-72 bytes, shared by the three fictional accounts)';

    public function test_demo_uses_real_stock_operations_and_refuses_duplicate_creation(): void
    {
        $password = Str::random(24);

        $this->artisan('stockflow:demo')
            ->expectsQuestion(self::PASSWORD_PROMPT, $password)
            ->assertSuccessful();

        $admin = User::query()->where('email', 'admin@stockflow.example')->sole();
        $manager = User::query()->where('email', 'manager@stockflow.example')->sole();
        $operator = User::query()->where('email', 'operator@stockflow.example')->sole();

        $this->assertSame(UserRole::Admin, $admin->role);
        $this->assertSame(UserRole::Manager, $manager->role);
        $this->assertSame(UserRole::Operator, $operator->role);

        foreach ([$admin, $manager, $operator] as $actor) {
            $this->assertTrue($actor->hasVerifiedEmail());
            $this->assertTrue($actor->is_active);
            $this->assertTrue(Hash::check($password, $actor->password));
        }

        $this->assertDatabaseCount('users', 3);
        $this->assertDatabaseCount('stock_documents', 6);
        $this->assertDatabaseCount('stock_document_reversals', 1);
        $this->assertDatabaseCount('stock_movements', 10);
        $this->assertDatabaseCount('inventory_balances', 6);
        $this->assertDatabaseCount('inventory_minimums', 3);

        $this->assertSame(2, StockDocument::query()->where('status', StockDocumentStatus::Draft)->count());
        $this->assertSame(1, StockDocument::query()->where('status', StockDocumentStatus::Reversed)->count());

        $overview = app(GetInventoryOverview::class);

        foreach ([$manager, $operator] as $scopedActor) {
            $rows = $overview->handle($scopedActor, search: 'DEMO-BOLT')->getCollection();
            $this->assertCount(1, $rows);
            $this->assertSame('WH-A', $rows->sole()->warehouse_code);
            $this->assertSame('0.000', $rows->sole()->quantity);
            $this->assertSame('0.000', $rows->sole()->total_quantity);
            $this->assertTrue($rows->sole()->is_low_stock);
        }

        $adminRows = $overview->handle($admin, search: 'DEMO-BOLT')->getCollection();
        $this->assertCount(2, $adminRows);

        foreach ($adminRows as $row) {
            $this->assertSame('24.000', $row->total_quantity);
        }

        $this->assertSame([], DB::select(<<<'SQL'
            SELECT b.id
            FROM inventory_balances AS b
            FULL OUTER JOIN (
                SELECT product_id, warehouse_id, SUM(quantity_delta) AS quantity
                FROM stock_movements
                GROUP BY product_id, warehouse_id
            ) AS l
                ON l.product_id = b.product_id AND l.warehouse_id = b.warehouse_id
            WHERE b.id IS NULL
                OR l.product_id IS NULL
                OR b.quantity IS DISTINCT FROM l.quantity
            SQL));

        $this->artisan('stockflow:demo')
            ->expectsQuestion(self::PASSWORD_PROMPT, Str::random(24))
            ->assertFailed();

        $this->assertDatabaseCount('stock_documents', 6);
        $this->assertDatabaseCount('stock_movements', 10);
        $this->assertDatabaseCount('users', 3);
        $this->assertTrue(Hash::check($password, $admin->refresh()->password));
    }

    public function test_default_seeding_does_not_create_credentials(): void
    {
        $this->seed();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('stock_documents', 0);
    }

    public function test_demo_rejects_an_invalid_password_without_creating_data(): void
    {
        $this->artisan('stockflow:demo')
            ->expectsQuestion(self::PASSWORD_PROMPT, 'short')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('stock_documents', 0);
    }

    public function test_demo_refuses_production_environment(): void
    {
        $this->app->instance('env', 'production');

        try {
            $this->artisan('stockflow:demo')->assertFailed();
        } finally {
            $this->app->instance('env', 'testing');
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('stock_documents', 0);
    }
}
