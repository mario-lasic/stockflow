<?php

namespace App\Actions\Fortify;

use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Fortify;

class AttemptActiveUserAuthentication extends AttemptToAuthenticate
{
    public function handle($request, $next)
    {
        $authenticated = DB::transaction(function () use ($request): bool {
            AdministratorContinuityLock::acquire();

            return $this->guard->attempt(
                [
                    Fortify::username() => $request->input(Fortify::username()),
                    'password' => $request->input('password'),
                    'is_active' => true,
                ],
                $request->boolean('remember'));
        });

        if ($authenticated) {
            return $next($request);
        }
        $this->throwFailedAuthenticationException($request);
    }
}
