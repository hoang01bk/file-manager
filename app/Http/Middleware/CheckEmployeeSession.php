<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CheckEmployeeSession
{
    public function handle(Request $request, Closure $next)
    {
        if (! $request->attributes->get('partner_portal')) {
            $guard = Auth::guard('web');
            $user = $guard->user();
            if ($user && ($user->locked_at || (int) $user->auth_version !== $request->session()->get('web_auth_version', 0))) {
                $guard->logoutCurrentDevice();
                $request->session()->forget(['web_auth_version', 'display_name', 'auth.password_confirmed_at']);
                $request->session()->regenerate(true);
            }
        }

        return $next($request);
    }
}
