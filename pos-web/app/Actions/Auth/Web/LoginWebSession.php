<?php

namespace App\Actions\Auth\Web;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Login web berbasis session (bukan Sanctum token seperti jalur Android).
 * Rate limit per email+IP supaya form login tidak jadi oracle password.
 */
class LoginWebSession
{
    public function handle(Request $request, string $email, string $password, bool $remember = false): User
    {
        $email = mb_strtolower(trim($email));
        $key = 'login:'.$email.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Terlalu banyak percobaan. Coba lagi dalam '
                    .RateLimiter::availableIn($key).' detik.',
            ]);
        }

        $matches = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->limit(2)
            ->get();
        $user = $matches->count() === 1 ? $matches->first() : null;

        if (! $user || ! $user->isActive() || ! $user->password || ! Hash::check($password, $user->password)) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages([
                'email' => 'Email atau password salah.',
            ]);
        }

        RateLimiter::clear($key);
        Auth::login($user, $remember);
        $request->session()->regenerate();

        return $user->refresh();
    }
}
