<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ! $user->isActive()) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Akun ini dinonaktifkan.'], 403);
            }

            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('error', 'Akun ini dinonaktifkan.');
        }

        if ($user !== null && $user->must_change_password) {
            if ($request->is('api/*')) {
                if ($request->is('api/v1/auth/password')) {
                    return $next($request);
                }

                return response()->json([
                    'message' => 'Password sementara wajib diganti sebelum menggunakan aplikasi.',
                    'code' => 'password_change_required',
                ], 403);
            }

            if (! $request->routeIs('account.password.edit', 'account.password.update', 'logout')) {
                return redirect()->route('account.password.edit')
                    ->with('notice', 'Ganti password sementara sebelum melanjutkan.');
            }
        }

        return $next($request);
    }
}
