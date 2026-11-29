<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminAuthenticate
{
    public function handle(Request $request, Closure $next): Response
    {
        $userId = $request->session()->get(config('admin.session_key'));

        $user = is_numeric($userId)
            ? User::query()->whereKey($userId)->where('is_admin', true)->whereNull('tenant_id')->first()
            : null;

        if ($user === null) {
            $request->session()->forget(config('admin.session_key'));

            return redirect()->route('admin.login');
        }

        $request->attributes->set('adminUser', $user);

        return $next($request);
    }
}
