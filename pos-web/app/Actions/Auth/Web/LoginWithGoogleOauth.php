<?php

namespace App\Actions\Auth\Web;

use App\Actions\Auth\UpsertGoogleUser;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * Login web via OAuth redirect Google (Socialite). Bedanya dengan
 * AuthenticateWithGoogle (Android) hanya di cara mendapatkan klaim dan cara
 * menerbitkan sesi. Akun baru pending; pembuatan toko menunggu onboarding.
 */
class LoginWithGoogleOauth
{
    public function __construct(
        private readonly UpsertGoogleUser $upsertUser,
    ) {}

    public function handle(Request $request, SocialiteUser $googleUser): User
    {
        $user = DB::transaction(function () use ($googleUser): User {
            $user = $this->upsertUser->handle([
                'sub' => (string) $googleUser->getId(),
                'email' => (string) $googleUser->getEmail(),
                'email_verified' => true, // GoogleController checks verified profile before calling this action.
                'name' => $googleUser->getName(),
                'picture' => $googleUser->getAvatar(),
            ]);

            return $user;
        });

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return $user->refresh();
    }
}
