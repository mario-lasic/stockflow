<?php

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestingDatabaseGuard;

$basePath = dirname(__DIR__, 3);
require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'Worker failed: '.$error::class.PHP_EOL);
    exit(1);
});

TestingDatabaseGuard::ensureSafe();

$email = $argv[1] ?? throw new InvalidArgumentException('Missing email.');
$remember = match ($argv[2] ?? null) {
    '0' => false,
    '1' => true,
    default => throw new InvalidArgumentException('Expected remember flag 0 or 1.'),
};

config(['session.driver' => 'array', 'cache.default' => 'array', 'hashing.bcrypt.rounds' => 4]);

$request = Request::create(route('login.store'), 'POST', [
    'email' => $email,
    'password' => 'password',
    'remember' => $remember,
], server: ['HTTP_ACCEPT' => 'application/json']);

$kernel = $app->make(HttpKernel::class);
$pid = (int) DB::scalar('SELECT pg_backend_pid()', useReadPdo: false);
fwrite(STDERR, "WORKER_BACKEND_PID={$pid}\n");
fflush(STDERR);

$response = $kernel->handle($request);
$status = $response->getStatusCode();

if (! in_array($status, [200, 422], true)) {
    throw new RuntimeException("Unexpected authentication response: HTTP {$status}.");
}

$body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
$guard = Auth::guard('web');
$cookieNames = array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies());

$result = [
    'http_status' => $status,
    'invalid_credentials' => ($body['errors']['email'][0] ?? null) === trans('auth.failed'),
    'user_id' => $guard->id(),
    'session_version' => $request->session()->get('auth.session_version'),
    'remember_cookie' => in_array($guard->getRecallerName(), $cookieNames, true),
];

$kernel->terminate($request, $response);
echo json_encode($result, JSON_THROW_ON_ERROR);
exit($status === 200 ? 0 : 2);
