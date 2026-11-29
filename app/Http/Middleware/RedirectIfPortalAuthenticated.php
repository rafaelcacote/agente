<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RedirectIfPortalAuthenticated
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->session()->get(config('portal.session_key'))) {
            return redirect()->route('portal.home');
        }

        return $next($request);
    }
}
