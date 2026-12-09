<?php

namespace App\Actions\Auth;

use App\Models\User;
use App\Support\AuthResponse;
use Illuminate\Support\Facades\DB;

/**
 * Registrasi akun baru via email/password. Membuat akun pending tanpa toko;
 * toko pertama dan role Owner baru diberikan setelah onboarding lengkap.
 * Respons mengikuti auth payload dengan token dan status onboarding.
 */
class RegisterWithPassword
{
    public function handle(string $name, string $email, string $password): array
    {
        $email = mb_strtolower(trim($email));

        return DB::transaction(function () use ($name, $email, $password): array {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password, // di-hash otomatis via cast 'hashed'
            ]);
            $user->forceFill(['onboarding_status' => 'pending'])->save();

            $token = $user->createToken('carubra-pos')->plainTextToken;

            return AuthResponse::payload($user, $token);
        });
    }
}
