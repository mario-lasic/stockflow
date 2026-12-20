<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Categories\CreateCategory;
use App\Actions\Documents\ReverseStockDocument;
use App\Actions\Inventory\SetInventoryMinimum;
use App\Actions\Issues\CreateIssueDraft;
use App\Actions\Issues\PostIssue;
use App\Actions\Products\CreateProduct;
use App\Actions\Receipts\CreateReceiptDraft;
use App\Actions\Receipts\PostReceipt;
use App\Actions\Suppliers\CreateSupplier;
use App\Actions\Warehouses\AssignWarehouse;
use App\Actions\Warehouses\CreateWarehouse;
use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\User;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CreatePortfolioDemo extends Command
{
    protected $signature = 'stockflow:demo';

    protected $description = 'Create fictional portfolio data in an empty local StockFlow database';

    public function handle(): int
    {
        if (! $this->hasSafeDatabase()) {
            $this->error('Demo data requires a local stockflow_dev database using the stockflow_dev login, or the isolated stockflow_test database during tests.');

            return self::FAILURE;
        }

        $password = $this->secret('Choose a local demo password (12-72 bytes, shared by the three fictional accounts)');

        if (! is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
            $this->error('The demo password must contain between 12 and 72 bytes.');

            return self::FAILURE;
        }

        $created = DB::transaction(function () use ($password): bool {
            AdministratorContinuityLock::acquire();

            foreach (['users', 'warehouses', 'categories', 'products', 'suppliers', 'stock_documents', 'stock_movements', 'stock_document_reversals', 'inventory_balances', 'inventory_minimums'] as $table) {
                if (DB::table($table)->exists()) {
                    return false;
                }
            }

            $this->createDemoData($password);

            return true;
        }, 3);

        if (! $created) {
            $this->error('Demo creation requires an empty migrated database. No existing records were changed.');

            return self::FAILURE;
        }

        $this->info('Portfolio demo created.');
        $this->line('Administrator: admin@stockflow.example');
        $this->line('Manager: manager@stockflow.example');
        $this->line('Operator: operator@stockflow.example');
        $this->line('Use the password you entered. See docs/demo-walkthrough.md.');

        return self::SUCCESS;
    }

    private function hasSafeDatabase(): bool
    {
        $expectedIdentity = match (true) {
            app()->environment('local') => 'stockflow_dev',
            app()->environment('testing') => 'stockflow_test',
            default => null,
        };

        if ($expectedIdentity === null || config('database.default') !== 'pgsql') {
            return false;
        }

        $connection = DB::connection();

        if ($connection->getDriverName() !== 'pgsql'
            || $connection->getDatabaseName() !== $expectedIdentity
            || $connection->getConfig('username') !== $expectedIdentity) {
            return false;
        }

        $identity = DB::selectOne(
            'SELECT current_database() AS db_name, current_user AS db_user',
            useReadPdo: false,
        );

        return $identity !== null
            && $identity->db_name === $expectedIdentity
            && $identity->db_user === $expectedIdentity;
    }

    private function createDemoData(string $password): void
    {
        // Bootstrap fictional verified identities without sending onboarding mail.
        // Never use this command to provision real accounts.
        $admin = $this->createDemoUser('Demo Administrator', 'admin@stockflow.example', UserRole::Admin, $password);
        $manager = $this->createDemoUser('Demo Manager', 'manager@stockflow.example', UserRole::Manager, $password);
        $operator = $this->createDemoUser('Demo Operator', 'operator@stockflow.example', UserRole::Operator, $password);

        $warehouses = app(CreateWarehouse::class);
        $warehouseA = $warehouses->handle($admin, 'WH-A', 'Central Warehouse', '10 Example Industrial Way');
        $warehouseB = $warehouses->handle($admin, 'WH-B', 'Regional Warehouse', '20 Example Industrial Way');

        foreach ([$manager, $operator] as $user) {
            app(AssignWarehouse::class)->handle($admin, $user, $warehouseA);
        }

        $categories = app(CreateCategory::class);
        $fasteners = $categories->handle($admin, 'Fasteners');
        $electrical = $categories->handle($admin, 'Electrical');
        $maintenance = $categories->handle($admin, 'Maintenance');

        $products = app(CreateProduct::class);
        $bolt = $products->handle($admin, $fasteners->id, 'DEMO-BOLT', 'Hex Bolt M8', 'Walkthrough product; starts at zero in WH-A.', UnitOfMeasurement::Piece->value);
        $nut = $products->handle($admin, $fasteners->id, 'DEMO-NUT', 'Hex Nut M8', null, UnitOfMeasurement::Piece->value);
        $washer = $products->handle($admin, $fasteners->id, 'DEMO-WASHER', 'Flat Washer M8', null, UnitOfMeasurement::Piece->value);
        $cable = $products->handle($admin, $electrical->id, 'DEMO-CABLE', 'Industrial Cable', null, UnitOfMeasurement::Meter->value);
        $oil = $products->handle($admin, $maintenance->id, 'DEMO-OIL', 'Machine Lubricant', null, UnitOfMeasurement::Liter->value);

        $suppliers = app(CreateSupplier::class);
        $supplier = $suppliers->handle($admin, 'Example Industrial Supply', 'Demo Contact', 'orders@industrial.example', null, '1 Example Supply Road');
        $suppliers->handle($admin, 'Example Electrical Supply', null, 'orders@electrical.example', null, null);

        $receipts = app(CreateReceiptDraft::class);
        $postReceipt = app(PostReceipt::class);
        $issues = app(CreateIssueDraft::class);
        $postIssue = app(PostIssue::class);

        $openingA = $receipts->handle($admin, $warehouseA->id, $supplier->id, 'DEMO-OPEN-A', [
            ['product_id' => $nut->id, 'quantity' => '60'],
            ['product_id' => $washer->id, 'quantity' => '18'],
            ['product_id' => $cable->id, 'quantity' => '12.750'],
            ['product_id' => $oil->id, 'quantity' => '4.500'],
        ]);
        $postReceipt->handle($admin, $openingA, $openingA->lock_version);

        $openingB = $receipts->handle($admin, $warehouseB->id, $supplier->id, 'DEMO-OPEN-B', [
            ['product_id' => $bolt->id, 'quantity' => '24'],
            ['product_id' => $cable->id, 'quantity' => '30.125'],
        ]);
        $postReceipt->handle($admin, $openingB, $openingB->lock_version);

        $consumption = $issues->handle($operator, $warehouseA->id, 'Workshop maintenance', 'DEMO-USE-A', [
            ['product_id' => $nut->id, 'quantity' => '5'],
            ['product_id' => $cable->id, 'quantity' => '0.750'],
        ]);
        $postIssue->handle($operator, $consumption, $consumption->lock_version);

        $correction = $issues->handle($operator, $warehouseA->id, 'Demonstration consumption', 'DEMO-CORRECTION', [
            ['product_id' => $washer->id, 'quantity' => '3'],
        ]);
        $correction = $postIssue->handle($operator, $correction, $correction->lock_version);
        app(ReverseStockDocument::class)->handle($manager, $correction, $correction->lock_version, 'Demonstration correction');

        $minimum = app(SetInventoryMinimum::class);
        $minimum->handle($manager, $bolt, $warehouseA, '3');
        $minimum->handle($manager, $nut, $warehouseA, '10');
        $minimum->handle($manager, $oil, $warehouseA, '5');

        // Prepared drafts let reviewers rehearse the complete workflow themselves.
        $receipts->handle($manager, $warehouseA->id, $supplier->id, 'DEMO-WALKTHROUGH-RECEIPT', [
            ['product_id' => $bolt->id, 'quantity' => '8'],
        ]);
        $issues->handle($operator, $warehouseA->id, 'Walkthrough consumption', 'DEMO-WALKTHROUGH-ISSUE', [
            ['product_id' => $bolt->id, 'quantity' => '6'],
        ]);
    }

    private function createDemoUser(string $name, string $email, UserRole $role, string $password): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'role' => $role,
            'password' => $password,
            'is_active' => true,
            'email_verified_at' => now(),
        ])->save();

        return $user;
    }
}
