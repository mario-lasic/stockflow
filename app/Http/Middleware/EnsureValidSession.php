<?php

namespace App\Http\Middleware;

use App\Models\User;
use Auth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureValidSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');

        /** @var User|null $user */
        $user = $guard->user();

        if ($user === null) {
            return $next($request);
        }

        $sessionVersion =
            $request->session()
                ->get('auth.session_version');

        if ($user->is_active
            && $user->session_version === $sessionVersion) {
            return $next($request);
        }

        $guard->logoutCurrentDevice();
        $request->session()
            ->invalidate();
        $request->session()
            ->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
