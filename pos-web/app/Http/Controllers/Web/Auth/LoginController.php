<?php

namespace App\Http\Controllers\Web\Auth;

use App\Actions\Auth\Web\LoginWebSession;
use App\Http\Controllers\Controller;
use App\Http\Requests\Web\LoginWebRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'googleEnabled' => filled(config('services.google.client_secret')),
        ]);
    }

    public function store(LoginWebRequest $request, LoginWebSession $action): RedirectResponse
    {
        $user = $action->handle(
            $request,
            $request->validated('email'),
            $request->validated('password'),
            (bool) $request->validated('remember', false),
        );

        if ($user->must_change_password) {
            return redirect()->route('account.password.edit')
                ->with('notice', 'Ganti password sementara sebelum melanjutkan.');
        }

        if ($user->onboarding_status === 'pending') {
            return redirect()->route('onboarding.show');
        }

        if (! $user->stores()->whereNull('stores.archived_at')->exists()) {
            return $user->isSuperadmin()
                ? redirect()->route('admin.dashboard')
                : redirect()->route('stores.unavailable');
        }

        // A remembered outlet is not a fresh choice for this login session.
        $request->session()->forget(['selected_store_id', 'selected_store_user_id']);
        $request->session()->put('store_selection_required', true);

        return redirect()->route('stores.select');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
