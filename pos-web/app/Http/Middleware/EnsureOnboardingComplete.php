<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOnboardingComplete
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && $user->onboarding_status === 'pending') {
            if ($request->is('api/*')) {
                if (! $request->is('api/v1/onboarding', 'api/v1/onboarding/complete', 'api/v1/auth/me', 'api/v1/auth/logout', 'api/v1/auth/password')) {
                    return response()->json([
                        'message' => 'Selesaikan pengaturan usaha sebelum menggunakan POS.',
                        'code' => 'onboarding_required',
                    ], 403);
                }
            } elseif (! $request->routeIs('onboarding.show', 'onboarding.save', 'onboarding.complete', 'account.password.edit', 'account.password.update', 'logout')) {
                return redirect()->route('onboarding.show');
            }
        }

        return $next($request);
    }
}
