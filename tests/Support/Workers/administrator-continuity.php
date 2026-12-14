<?php

use App\Actions\Users\ChangeUserRole;
use App\Actions\Users\DeactivateUser;
use App\Enums\UserRole;
use App\Exceptions\Users\LastEligibleAdministratorException;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestingDatabaseGuard;

$basePath = dirname(__DIR__, 3);
require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'Worker failed: '.$error::class.PHP_EOL);
    exit(1);
});

TestingDatabaseGuard::ensureSafe();

$operation = $argv[1] ?? '';
if (! in_array($operation, ['deactivate', 'demote'], true)) {
    throw new InvalidArgumentException('Expected deactivate or demote.');
}

$actor = User::query()->findOrFail($argv[2] ?? throw new InvalidArgumentException('Missing actor ID.'));
$target = isset($argv[3]) ? User::query()->findOrFail($argv[3]) : $actor;

$pid = (int) DB::scalar('SELECT pg_backend_pid()', useReadPdo: false);
fwrite(STDERR, "WORKER_BACKEND_PID={$pid}\n");
fflush(STDERR);

$result = ['operation' => $operation, 'user_id' => $target->id];

try {
    if ($operation === 'deactivate') {
        (new DeactivateUser)->handle($actor, $target);
    } else {
        (new ChangeUserRole)->handle($actor, $target, UserRole::Operator);
    }

    echo json_encode($result + ['status' => 'success'], JSON_THROW_ON_ERROR);
} catch (LastEligibleAdministratorException) {
    echo json_encode($result + [
        'status' => 'rejected',
        'reason' => 'last_eligible_administrator',
    ], JSON_THROW_ON_ERROR);

    exit(2);
}
