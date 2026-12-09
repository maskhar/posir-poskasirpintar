<?php

namespace App\Actions\Onboarding;

use App\Models\BusinessProfile;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

class CompleteOnboarding
{
    /** @return array{status:string,draft:array<string,mixed>} */
    public function handle(User $user): array
    {
        return DB::transaction(function () use ($user): array {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($user->onboarding_status === 'completed') {
                return ['status' => 'completed', 'draft' => $user->onboarding_data ?? []];
            }

            $draft = $user->onboarding_data ?? [];
            $validator = validator($draft, [
                'owner_name' => ['required', 'string', 'max:255'],
                'owner_phone' => ['nullable', 'string', 'max:24'],
                'business_name' => ['required', 'string', 'max:255'],
                'business_type' => ['required', 'string', 'max:80'],
                'store_name' => ['required', 'string', 'max:255'],
                'store_address' => ['required', 'string', 'max:500'],
                'store_phone' => ['nullable', 'string', 'max:24'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            // A pending public signup must never become staff/Owner of an
            // existing tenant through onboarding; account links stay separate.
            if ($user->stores()->exists() || Store::query()->where('owner_id', $user->id)->exists()) {
                throw ValidationException::withMessages(['onboarding' => 'Akun ini sudah terhubung ke toko. Hubungi pemilik toko.']);
            }

            $user->forceFill([
                'name' => $draft['owner_name'],
                'phone' => $draft['owner_phone'] ?? null,
            ])->save();

            BusinessProfile::query()->updateOrCreate(
                ['owner_id' => $user->id],
                ['name' => $draft['business_name'], 'type' => $draft['business_type']],
            );

            $store = Store::create([
                'owner_id' => $user->id,
                'name' => $draft['store_name'],
                'address' => $draft['store_address'],
                'phone' => $draft['store_phone'] ?? null,
            ]);
            $user->stores()->attach($store->id, ['role' => 'owner']);

            app(PermissionRegistrar::class)->setPermissionsTeamId($store->id);
            $user->assignRole('owner');

            $user->forceFill([
                'current_store_id' => $store->id,
                'onboarding_status' => 'completed',
            ])->save();

            return ['status' => 'completed', 'draft' => $draft];
        });
    }
}
