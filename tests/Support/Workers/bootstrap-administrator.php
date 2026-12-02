<?php

use App\Actions\Auth\BootstrapAdministrator;
use App\Exceptions\Auth\BootstrapNotAllowedException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$basePath = dirname(__DIR__, 3);

require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';

$app->make(Kernel::class)
    ->bootstrap();

$environment = app()->environment();
if ($environment !== 'testing') {
    throw new RuntimeException("Invalid environment: expected 'testing', got '{$environment}'.");
}

$driver = DB::getDriverName();
if ($driver !== 'pgsql') {
    throw new RuntimeException("Invalid database driver: expected 'pgsql', got '{$driver}'.");
}

if (config('database.default') !== 'pgsql') {
    throw new RuntimeException("Invalid database default: expected 'pgsql'.");
}

if (DB::connection()
    ->getDatabaseName() !== 'stockflow_test') {
    throw new RuntimeException("Invalid database name: expected 'stockflow_test'.");
}

if (DB::connection()
    ->getConfig('username') !== 'stockflow_test') {
    throw new RuntimeException("Invalid database username: expected 'stockflow_test'.");
}

$identity = DB::selectOne(
    'SELECT current_database() AS db_name,
            current_user AS db_user,
            pg_backend_pid() AS backend_pid',
    useReadPdo: false,
);

if ($identity === null) {
    throw new RuntimeException(
        'Failed to retrieve database identity.'
    );
}

if ($identity->db_name !== 'stockflow_test') {
    throw new RuntimeException("Invalid database name: expected 'stockflow_test', got '$identity->db_name'.");
}

if ($identity->db_user !== 'stockflow_test') {
    throw new RuntimeException("Invalid database user: expected 'stockflow_test', got '$identity->db_user'.");
}

$mode = $argv[1] ?? 'identity';

if (! in_array($mode, ['identity', 'bootstrap'], true)) {
    throw new RuntimeException("Unsupported worker mode: {$mode}.");
}

if ($mode === 'identity') {
    echo json_encode([
        'environment' => $environment,
        'database' => $identity->db_name,
        'username' => $identity->db_user,
        'backend_pid' => $identity->backend_pid,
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
    "BOOTSTRAP_BACKEND_PID={$identity->backend_pid}\n",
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
