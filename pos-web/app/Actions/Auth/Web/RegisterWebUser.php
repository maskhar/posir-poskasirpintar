<?php

namespace App\Actions\Auth\Web;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Registrasi lewat web: buat user pending tanpa toko lalu login session.
 * Toko dan role Owner diberikan setelah onboarding lengkap.
 */
class RegisterWebUser
{
    public function handle(Request $request, string $name, string $email, string $password): User
    {
        $email = mb_strtolower(trim($email));
        $user = DB::transaction(function () use ($name, $email, $password): User {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password, // di-hash otomatis via cast 'hashed'
            ]);
            $user->forceFill(['onboarding_status' => 'pending'])->save();

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();

        return $user->refresh();
    }
}
