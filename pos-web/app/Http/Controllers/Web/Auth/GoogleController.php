<?php

namespace App\Http\Controllers\Web\Auth;

use App\Actions\Auth\Web\LoginWithGoogleOauth;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;

/**
 * Login Google untuk web (OAuth redirect). Jalur Android tetap memakai
 * verifikasi ID token di Api\V1\AuthController — keduanya berbagi
 * UpsertGoogleUser supaya user yang dihasilkan identik.
 */
class GoogleController extends Controller
{
    public function redirect(): SymfonyRedirect
    {
        abort_unless(filled(config('services.google.client_secret')), 404);

        return Socialite::driver('google')->redirect();
    }

    public function callback(Request $request, LoginWithGoogleOauth $action): RedirectResponse
    {
        abort_unless(filled(config('services.google.client_secret')), 404);

        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (\Throwable $e) {
            // Pesan asli Socialite bocor detail konfigurasi — cukup dicatat.
            Log::warning('google oauth callback gagal', ['error' => $e->getMessage()]);

            return redirect()->route('login')
                ->with('error', 'Login Google gagal atau dibatalkan. Coba lagi.');
        }

        if (blank($googleUser->getEmail())) {
            return redirect()->route('login')
                ->with('error', 'Akun Google ini tidak memberikan alamat email.');
        }

        // Socialite Google obtains its profile from Google's userinfo endpoint.
        // Never link an existing local account based on an unverified email.
        $profile = method_exists($googleUser, 'getRaw') ? $googleUser->getRaw() : [];
        if (($profile['email_verified'] ?? $profile['verified_email'] ?? false) !== true) {
            return redirect()->route('login')
                ->with('error', 'Alamat email akun Google belum terverifikasi.');
        }

        $email = mb_strtolower(trim($googleUser->getEmail()));
        abort_unless(config('platform.public_registration') || User::query()
            ->where('google_id', $googleUser->getId())
            ->orWhereRaw('LOWER(email) = ?', [$email])
            ->exists(), 404);
        try {
            $user = $action->handle($request, $googleUser);
        } catch (ValidationException $exception) {
            return redirect()->route('login')
                ->with('error', 'Akun Google tidak dapat dikaitkan dengan email ini.');
        }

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

        $request->session()->forget(['selected_store_id', 'selected_store_user_id']);
        $request->session()->put('store_selection_required', true);

        return redirect()->route('stores.select');
    }
}
