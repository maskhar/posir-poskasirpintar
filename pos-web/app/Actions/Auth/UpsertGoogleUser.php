<?php

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Menemukan/membuat user dari klaim Google. Dipakai dua jalur login yang
 * berbeda tapi harus menghasilkan user yang sama persis: verifikasi ID token
 * (Android, AuthenticateWithGoogle) dan OAuth redirect (web, Socialite).
 *
 * Pencocokan: google_id dulu, lalu email — supaya akun yang lahir dari
 * register email/password tidak terduplikasi saat pemiliknya login Google.
 */
class UpsertGoogleUser
{
    /**
     * @param  array{sub:string,email:string,email_verified:bool,name?:string|null,picture?:string|null}  $claims
     */
    public function handle(array $claims): User
    {
        if (($claims['email_verified'] ?? false) !== true) {
            throw ValidationException::withMessages(['id_token' => 'Email akun Google belum terverifikasi.']);
        }

        $email = mb_strtolower(trim($claims['email']));
        $subjectUser = User::query()->where('google_id', $claims['sub'])->first();
        $emailUser = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if (($subjectUser && $emailUser && $subjectUser->id !== $emailUser->id)
            || ($emailUser && filled($emailUser->google_id) && $emailUser->google_id !== $claims['sub'])) {
            throw ValidationException::withMessages(['id_token' => 'Akun Google tidak dapat dikaitkan dengan email ini.']);
        }

        // An unverified password signup can claim anyone's email address.
        // Never let the real Google owner take over that local account by
        // matching email alone: require a previously verified local address
        // or explicit authenticated account linking in a separate flow.
        if (! $subjectUser && $emailUser && $emailUser->email_verified_at === null) {
            throw ValidationException::withMessages([
                'id_token' => 'Email akun lama belum diverifikasi. Masuk dengan password akun lama untuk mengelola akun tersebut.',
            ]);
        }

        $user = $subjectUser ?? $emailUser ?? new User;

        if ($user->exists && ! $user->isActive()) {
            throw ValidationException::withMessages(['id_token' => 'Akun ini dinonaktifkan.']);
        }

        if (! $user->exists && ! config('platform.public_registration')) {
            throw new NotFoundHttpException('Akun belum dibuat oleh pengelola platform.');
        }

        if (! $user->exists) {
            $user->onboarding_status = 'pending';
        }

        $user->fill([
            'name' => $user->name ?: ($claims['name'] ?? $email),
            'email' => $email,
            'google_id' => $claims['sub'],
            'avatar_url' => $claims['picture'] ?? $user->avatar_url,
        ]);
        if ($user->email_verified_at === null) {
            $user->email_verified_at = now();
        }
        $user->save();

        return $user;
    }
}
