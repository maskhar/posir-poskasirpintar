<?php

namespace App\Actions\Onboarding;

use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SaveOnboardingDraft
{
    private const FIELDS = [
        'owner_name', 'owner_phone', 'business_name', 'business_type',
        'store_name', 'store_address', 'store_phone',
    ];

    /** @param array<string,mixed> $input
     *  @return array{status:string,draft:array<string,mixed>}
     */
    public function handle(User $user, array $input): array
    {
        if ($user->onboarding_status !== 'pending') {
            throw ValidationException::withMessages(['onboarding' => 'Pengaturan awal akun ini sudah selesai.']);
        }

        $validated = Validator::make(Arr::only($input, self::FIELDS), [
            'owner_name' => ['sometimes', 'required', 'string', 'max:255'],
            'owner_phone' => ['sometimes', 'nullable', 'string', 'max:24'],
            'business_name' => ['sometimes', 'required', 'string', 'max:255'],
            'business_type' => ['sometimes', 'required', 'string', 'max:80'],
            'store_name' => ['sometimes', 'required', 'string', 'max:255'],
            'store_address' => ['sometimes', 'required', 'string', 'max:500'],
            'store_phone' => ['sometimes', 'nullable', 'string', 'max:24'],
        ])->validate();

        $draft = array_merge($user->onboarding_data ?? [], $validated);
        $user->forceFill(['onboarding_data' => $draft])->save();

        return ['status' => 'pending', 'draft' => $draft];
    }
}
