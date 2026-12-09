<?php

namespace App\Actions\Auth;

use App\Contracts\GoogleTokenVerifier;
use App\Support\AuthResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Login via Google ID token: verifikasi token, cocokkan akun, terbitkan token.
 * Akun publik baru pending tanpa toko hingga onboarding lengkap.
 */
class AuthenticateWithGoogle
{
    public function __construct(
        private readonly GoogleTokenVerifier $verifier,
        private readonly UpsertGoogleUser $upsertUser,
    ) {}

    public function handle(string $idToken): array
    {
        $claims = $this->verifier->verify($idToken);
        if ($claims === null) {
            throw ValidationException::withMessages([
                'id_token' => 'Google ID token tidak valid.',
            ]);
        }

        $user = DB::transaction(function () use ($claims) {
            $user = $this->upsertUser->handle($claims);

            return $user->refresh();
        });

        $token = $user->createToken('carubra-pos')->plainTextToken;

        return AuthResponse::payload($user, $token);
    }
}
