<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePublicRegistration
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('platform.public_registration'), 404);

        return $next($request);
    }
}
