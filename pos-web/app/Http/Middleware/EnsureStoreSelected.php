<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Require an explicit shop choice once per web login, even for one shop. */
class EnsureStoreSelected
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null) {
            return redirect()->route('login');
        }

        // Set at real login/onboarding. Existing authenticated sessions and
        // test clients without that login event retain their old context.
        if (! (bool) $request->session()->get('store_selection_required', false)) {
            return $next($request);
        }

        if ($request->session()->get('selected_store_user_id') !== (int) $user->id
            || $request->session()->get('selected_store_id') !== (int) $user->current_store_id
            || ! $user->stores()->whereKey($user->current_store_id)
                ->whereNull('stores.archived_at')->exists()) {
            return redirect()->route('stores.select');
        }

        return $next($request);
    }
}
