<?php

namespace App\Actions\Onboarding;

use App\Models\User;

class GetOnboardingState
{
    /** @return array{status:string,draft:array<string,mixed>} */
    public function handle(User $user): array
    {
        return [
            'status' => $user->onboarding_status === 'pending' ? 'pending' : 'completed',
            'draft' => $user->onboarding_data ?? [],
        ];
    }
}
