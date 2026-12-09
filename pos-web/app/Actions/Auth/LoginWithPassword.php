<?php

namespace App\Actions\Auth;

use App\Models\User;
use App\Support\AuthResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Login email/password untuk Owner dan Kasir APK. Bentuk respons sama dengan
 * login Google.
 */
class LoginWithPassword
{
    public function handle(string $email, string $password): array
    {
        $matches = User::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])
            ->limit(2)
            ->get();
        $user = $matches->count() === 1 ? $matches->first() : null;

        if (! $user || ! $user->isActive() || ! $user->password || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => 'Email atau password salah.',
            ]);
        }

        $token = $user->createToken('carubra-pos')->plainTextToken;

        return AuthResponse::payload($user, $token);
    }
}
