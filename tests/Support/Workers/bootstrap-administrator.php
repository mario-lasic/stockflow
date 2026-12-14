<?php

use App\Actions\Auth\BootstrapAdministrator;
use App\Exceptions\Auth\BootstrapNotAllowedException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestingDatabaseGuard;

$basePath = dirname(__DIR__, 3);

require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';

$app->make(Kernel::class)
    ->bootstrap();

TestingDatabaseGuard::ensureSafe();

$backendPid = (int) DB::scalar(
    'SELECT pg_backend_pid()',
    useReadPdo: false,
);

$mode = $argv[1] ?? 'identity';

if (! in_array($mode, ['identity', 'bootstrap'], true)) {
    throw new RuntimeException("Unsupported worker mode: {$mode}.");
}

if ($mode === 'identity') {
    echo json_encode([
        'environment' => app()->environment(),
        'database' => DB::connection()->getDatabaseName(),
        'username' => DB::connection()->getConfig('username'),
        'backend_pid' => $backendPid,
    ], JSON_THROW_ON_ERROR);

    exit(0);
}

$name = 'StockFlow Administrator';

$email = $argv[2] ?? throw new RuntimeException(
    'Email argument is required.'
);

$password = 'SecureTestPassword123!';

$action = new BootstrapAdministrator;

fwrite(
    STDERR,
    "WORKER_BACKEND_PID={$backendPid}\n",
);

fflush(STDERR);

try {
    $user = $action->handle($name, $email, $password);

    echo json_encode([
        'status' => 'success',
        'user_id' => $user->id,
        'email' => $user->email,
    ], JSON_THROW_ON_ERROR);

    exit(0);
} catch (BootstrapNotAllowedException) {
    echo json_encode([
        'status' => 'rejected',
        'reason' => 'bootstrap_not_allowed',
    ], JSON_THROW_ON_ERROR);

    exit(2);
}
