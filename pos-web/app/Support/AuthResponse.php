<?php

namespace App\Support;

use App\Models\User;
use App\Actions\Onboarding\GetOnboardingState;

/**
 * Membentuk respons auth standar { token, user, stores } sesuai kontrak
 * docs/api-contract.md §2. Dipakai login Google & password + /auth/me.
 */
class AuthResponse
{
    public static function payload(User $user, ?string $token = null): array
    {
        $stores = $user->stores()->whereNull('stores.archived_at')->get();
        $currentStoreId = $stores->contains('id', $user->current_store_id)
            ? $user->current_store_id
            : $stores->first()?->id;

        $data = [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar_url' => $user->avatar_url,
                'current_store_id' => $currentStoreId,
                'must_change_password' => (bool) $user->must_change_password,
                'onboarding_status' => $user->onboarding_status === 'pending' ? 'pending' : 'completed',
            ],
            'onboarding' => app(GetOnboardingState::class)->handle($user),
            'stores' => $stores->map(fn ($store) => [
                'id' => $store->id,
                'name' => $store->name,
                'role' => $store->pivot->role,
            ])->values(),
        ];

        if ($token !== null) {
            $data = ['token' => $token] + $data;
        }

        return $data;
    }
}
