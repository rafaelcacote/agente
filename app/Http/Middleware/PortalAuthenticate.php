<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PortalAuthenticate
{
    public function handle(Request $request, Closure $next): Response
    {
        $userId = $request->session()->get(config('portal.session_key'));
        $user = is_numeric($userId)
            ? User::query()->with('tenant')->find($userId)
            : null;

        if ($user === null || $user->tenant === null || ! $user->tenant->is_active) {
            $request->session()->forget(config('portal.session_key'));

            return redirect()->route('portal.login');
        }

        $request->attributes->set('portalUser', $user);

        return $next($request);
    }
}
