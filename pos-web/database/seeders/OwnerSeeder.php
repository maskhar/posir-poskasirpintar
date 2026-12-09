<?php

namespace Database\Seeders;

use App\Actions\Auth\EnsureUserHasStore;
use App\Models\User;
use Illuminate\Database\Seeder;

class OwnerSeeder extends Seeder
{
    public function run(EnsureUserHasStore $stores): void
    {
        $seed = config('platform.owner_seed');
        if (blank($seed['email']) || blank($seed['password'])) {
            $this->command?->warn('OWNER_SEED_EMAIL / OWNER_SEED_PASSWORD kosong — owner dilewati.');

            return;
        }

        $owner = User::query()->firstOrCreate(['email' => $seed['email']], [
            'name' => $seed['name'],
            'password' => $seed['password'],
        ]);

        $stores->handle($owner);
    }
}
