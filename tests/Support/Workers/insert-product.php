<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestingDatabaseGuard;

$basePath = dirname(__DIR__, 3);

require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

TestingDatabaseGuard::ensureSafe();

$categoryId = (int) ($argv[1] ?? throw new RuntimeException('Category ID is required.'));
$sku = $argv[2] ?? throw new RuntimeException('SKU is required.');
$backendPid = (int) DB::scalar('SELECT pg_backend_pid()', useReadPdo: false);

fwrite(STDERR, "WORKER_BACKEND_PID={$backendPid}\n");
fflush(STDERR);

try {
    $id = DB::table('products')->insertGetId([
        'category_id' => $categoryId,
        'sku' => $sku,
        'name' => 'Worker product',
        'unit' => 'pcs',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    echo json_encode(['status' => 'inserted', 'id' => $id], JSON_THROW_ON_ERROR);

    exit(0);
} catch (QueryException $exception) {
    if ((string) $exception->getCode() !== '23505') {
        throw $exception;
    }

    echo json_encode(['status' => 'duplicate', 'sqlstate' => '23505'], JSON_THROW_ON_ERROR);

    exit(2);
}
