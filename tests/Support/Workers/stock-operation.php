<?php

use App\Actions\Documents\ReverseStockDocument;
use App\Actions\Issues\PostIssue;
use App\Actions\Products\ArchiveProduct;
use App\Actions\Products\UpdateProduct;
use App\Actions\Receipts\PostReceipt;
use App\Actions\Suppliers\ArchiveSupplier;
use App\Actions\Users\DeactivateUser;
use App\Actions\Warehouses\DeactivateWarehouse;
use App\Actions\Warehouses\RemoveWarehouseAssignment;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\TestingDatabaseGuard;

$basePath = dirname(__DIR__, 3);
require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'Worker failed: '.$error::class.': '.$error->getMessage().PHP_EOL);
    exit(1);
});

TestingDatabaseGuard::ensureSafe();

$operation = $argv[1] ?? throw new InvalidArgumentException('Operation is required.');
$actor = User::query()->findOrFail((int) ($argv[2] ?? throw new InvalidArgumentException('Actor ID is required.')));
$resourceId = (int) ($argv[3] ?? throw new InvalidArgumentException('Resource ID is required.'));
$extra = $argv[4] ?? '';

$resource = match ($operation) {
    'post', 'post-issue', 'reverse-document' => StockDocument::query()->findOrFail($resourceId),
    'archive-product', 'update-unit' => Product::query()->findOrFail($resourceId),
    'deactivate-warehouse' => Warehouse::query()->findOrFail($resourceId),
    'archive-supplier' => Supplier::query()->findOrFail($resourceId),
    'remove-assignment', 'deactivate-user' => User::query()->findOrFail($resourceId),
    default => throw new InvalidArgumentException('Unknown operation.'),
};

// Load the input model before attempting the lock so it may deliberately be stale.
$warehouse = $operation === 'remove-assignment'
    ? Warehouse::query()->findOrFail((int) $extra)
    : null;

$pid = (int) DB::scalar('SELECT pg_backend_pid()', useReadPdo: false);
fwrite(STDERR, "WORKER_BACKEND_PID={$pid}\n");
fflush(STDERR);

try {
    match ($operation) {
        'post' => app(PostReceipt::class)->handle($actor, $resource, (int) $extra),
        'post-issue' => app(PostIssue::class)->handle($actor, $resource, (int) $extra),
        'reverse-document' => app(ReverseStockDocument::class)->handle($actor, $resource, (int) $extra, 'Concurrent correction'),
        'archive-product' => app(ArchiveProduct::class)->handle($actor, $resource),
        'update-unit' => app(UpdateProduct::class)->handle($actor, $resource, $resource->category_id, $resource->name, $resource->description, 'pcs'),
        'deactivate-warehouse' => app(DeactivateWarehouse::class)->handle($actor, $resource),
        'archive-supplier' => app(ArchiveSupplier::class)->handle($actor, $resource),
        'remove-assignment' => app(RemoveWarehouseAssignment::class)->handle($actor, $resource, $warehouse),
        'deactivate-user' => app(DeactivateUser::class)->handle($actor, $resource),
    };

    echo json_encode(['status' => 'success'], JSON_THROW_ON_ERROR);
    exit(0);
} catch (AuthorizationException) {
    echo json_encode(['status' => 'rejected', 'reason' => 'authorization'], JSON_THROW_ON_ERROR);
    exit(2);
} catch (ValidationException $exception) {
    echo json_encode([
        'status' => 'rejected',
        'reason' => 'validation',
        'fields' => array_keys($exception->errors()),
    ], JSON_THROW_ON_ERROR);
    exit(2);
}
