<?php

namespace App\Actions\Fortify;

use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Fortify;

class AttemptActiveUserAuthentication extends AttemptToAuthenticate
{
    public function handle($request, $next)
    {
        if ($this->guard->attempt(
            [
                Fortify::username() => $request->input(Fortify::username()),
                'password' => $request->input('password'),
                'is_active' => true,
            ],
            $request->boolean('remember'))
        ) {
            return $next($request);
        }

        $this->throwFailedAuthenticationException($request);
    }
}
