<?php

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Contracts\GoogleTokenVerifier;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakeGoogleVerifier;

beforeEach(function () {
    $this->store = makeStore('Kedai Kopi');
    $this->owner = makeMember($this->store, 'owner');
    $this->store->update(['owner_id' => $this->owner->id]);
});

it('shows the active store members to its owner', function () {
    $this->actingAs($this->owner)
        ->get(route('store.members.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Store/Members')
            ->where('store.name', 'Kedai Kopi')
            ->has('members', 1)
            ->where('members.0.role', 'owner'));
});

it('creates a cashier account attached only to the owners active store', function () {
    seedRoles();

    $this->actingAs($this->owner)
        ->post(route('store.members.store'), [
            'name' => 'Kasir Pagi',
            'email' => 'kasir@example.test',
            'password' => 'password-awal-123',
            'password_confirmation' => 'password-awal-123',
        ])
        ->assertRedirect(route('store.members.index'))
        ->assertSessionHas('success');

    $cashier = User::query()->where('email', 'kasir@example.test')->firstOrFail();

    expect($cashier->current_store_id)->toBe($this->store->id)
        ->and($this->store->users()->whereKey($cashier->id)->first()?->pivot->role)->toBe('cashier')
        ->and($cashier->password)->not->toBe('password-awal-123');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->store->id);
    expect($cashier->hasRole('cashier'))->toBeTrue()
        ->and($cashier->hasRole('owner'))->toBeFalse()
        ->and($cashier->can('cashflow.manage'))->toBeFalse();
});

it('attaches an existing verified Google account without changing its credentials', function () {
    app()->bind(GoogleTokenVerifier::class, FakeGoogleVerifier::class);
    $googleCashier = User::factory()->create([
        'name' => 'Kasir Google',
        'email' => 'google-kasir@example.test',
        'google_id' => 'google-cashier-subject',
        'email_verified_at' => now(),
        'password' => Hash::make('personal-password-that-must-stay'),
    ]);
    $passwordHash = $googleCashier->password;

    $this->actingAs($this->owner)->post(route('store.members.store'), [
        'name' => 'Nama di form tidak mengubah profil existing',
        'email' => ' GOOGLE-KASIR@example.test ',
    ])->assertRedirect(route('store.members.index'))
        ->assertSessionHas('success');

    $googleCashier->refresh();
    expect($this->store->users()->whereKey($googleCashier->id)->first()?->pivot->role)->toBe('cashier')
        ->and($googleCashier->password)->toBe($passwordHash)
        ->and($googleCashier->google_id)->toBe('google-cashier-subject')
        ->and($googleCashier->current_store_id)->toBe($this->store->id)
        ->and($googleCashier->stores()->wherePivot('role', 'cashier')->count())->toBe(1);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->store->id);
    expect($googleCashier->hasRole('cashier'))->toBeTrue()
        ->and($googleCashier->can('cashflow.manage'))->toBeFalse();

    auth()->logout();
    $this->postJson('/api/v1/auth/google', [
        'id_token' => 'valid:google-cashier-subject:google-kasir@example.test',
    ])->assertOk()->assertJsonPath('user.id', $googleCashier->id)
        ->assertJsonPath('stores.0.role', 'cashier');
    expect($googleCashier->fresh()->password)->toBe($passwordHash);
});

it('allows an existing owner elsewhere to become a cashier in this store without changing the other role', function () {
    $otherStore = makeStore('Toko Owner Existing');
    $existingOwner = makeMember($otherStore, 'owner');
    $otherStore->update(['owner_id' => $existingOwner->id]);
    $existingOwner->forceFill([
        'email' => 'owner-juga-kasir@example.test',
        'email_verified_at' => now(),
    ])->save();

    $this->actingAs($this->owner)->post(route('store.members.store'), [
        'name' => $existingOwner->name,
        'email' => $existingOwner->email,
    ])->assertRedirect(route('store.members.index'));

    app(PermissionRegistrar::class)->setPermissionsTeamId($otherStore->id);
    expect($existingOwner->fresh()->stores()->whereKey($otherStore->id)->first()?->pivot->role)->toBe('owner')
        ->and($existingOwner->fresh()->hasRole('owner'))->toBeTrue();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->store->id);
    expect($existingOwner->fresh()->stores()->whereKey($this->store->id)->first()?->pivot->role)->toBe('cashier')
        ->and($existingOwner->fresh()->hasRole('cashier'))->toBeTrue();
});

it('turns a verified pending Google signup into a cashier without provisioning an owner store', function () {
    $pending = User::factory()->create([
        'email' => 'google-pending@example.test',
        'google_id' => 'pending-google-sub',
        'email_verified_at' => now(),
        'current_store_id' => null,
    ]);
    $pending->forceFill(['onboarding_status' => 'pending'])->save();

    $this->actingAs($this->owner)->post(route('store.members.store'), [
        'name' => $pending->name,
        'email' => $pending->email,
    ])->assertRedirect(route('store.members.index'));

    expect($pending->fresh()->onboarding_status)->toBe('completed')
        ->and($pending->fresh()->current_store_id)->toBe($this->store->id)
        ->and($pending->fresh()->stores()->count())->toBe(1)
        ->and($pending->fresh()->stores()->first()?->pivot->role)->toBe('cashier');
});

it('rejects a second active cashier store for the same verified account', function () {
    $otherStore = makeStore('Outlet Kasir Lama');
    $existingCashier = makeMember($otherStore, 'cashier');

    $this->actingAs($this->owner)->post(route('store.members.store'), [
        'name' => $existingCashier->name,
        'email' => $existingCashier->email,
    ])->assertSessionHasErrors('email');

    expect($this->store->users()->whereKey($existingCashier->id)->exists())->toBeFalse();
});

it('does not let an owner invite an unverified account or replace existing password', function () {
    $unverified = User::factory()->unverified()->create(['email' => 'unverified@example.test']);
    $existing = User::factory()->create(['email' => 'existing@example.test']);
    $originalHash = $existing->password;

    $this->actingAs($this->owner)->from(route('store.members.index'))
        ->post(route('store.members.store'), ['name' => 'U', 'email' => $unverified->email])
        ->assertSessionHasErrors('email');
    $this->actingAs($this->owner)->from(route('store.members.index'))
        ->post(route('store.members.store'), [
            'name' => 'E', 'email' => $existing->email,
            'password' => 'password-overwrite-123',
            'password_confirmation' => 'password-overwrite-123',
        ])->assertSessionHasErrors('password');

    expect($existing->fresh()->password)->toBe($originalHash)
        ->and($this->store->users()->whereKey($unverified->id)->exists())->toBeFalse()
        ->and($this->store->users()->whereKey($existing->id)->exists())->toBeFalse();
});

it('does not let a cashier create cashflow entries', function () {
    $cashier = makeMember($this->store, 'cashier');

    $this->actingAs($cashier)
        ->post(route('cashflow.store'), [
            'type' => 'expense',
            'amount' => 5000,
            'occurred_on' => '2026-12-03',
        ])
        ->assertForbidden();
});

it('does not let a cashier manage store members', function () {
    $cashier = makeMember($this->store, 'cashier');

    $this->actingAs($cashier)
        ->get(route('store.members.index'))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post(route('store.members.store'), [
            'name' => 'Kasir Kedua',
            'email' => 'kasir-kedua@example.test',
            'password' => 'password-awal-123',
            'password_confirmation' => 'password-awal-123',
        ])
        ->assertForbidden();

    expect(User::query()->where('email', 'kasir-kedua@example.test')->exists())->toBeFalse();
});

it('rejects duplicate email and mismatched initial passwords', function (array $payload, string $error) {
    User::factory()->create(['email' => 'sudah-ada@example.test']);

    $this->actingAs($this->owner)
        ->from(route('store.members.index'))
        ->post(route('store.members.store'), array_merge([
            'name' => 'Kasir Baru',
            'email' => 'kasir@example.test',
            'password' => 'password-awal-123',
            'password_confirmation' => 'password-awal-123',
        ], $payload))
        ->assertRedirect(route('store.members.index'))
        ->assertSessionHasErrors($error);
})->with([
    'existing account requires using its own password' => [['email' => 'sudah-ada@example.test'], 'password'],
    'existing account lookup normalizes case' => [['email' => 'SUDAH-ADA@example.test'], 'password'],
    'password mismatch' => [['password_confirmation' => 'tidak-sama-123'], 'password'],
]);

it('requires authentication to manage members', function () {
    $this->get(route('store.members.index'))->assertRedirect(route('login'));
    $this->post(route('store.members.store'), [])->assertRedirect(route('login'));
});

it('lets an owner edit a single-store cashier profile and replace its private photo', function () {
    Storage::fake('local');
    $cashier = makeMember($this->store, 'cashier');

    $this->actingAs($this->owner)
        ->post(route('store.members.update', $cashier), [
            'name' => 'Kasir Sore',
            'phone' => '+62 812 3456 7890',
            'avatar' => UploadedFile::fake()->image('avatar-pertama.png', 90, 90),
        ])
        ->assertRedirect(route('store.members.index'))
        ->assertSessionHas('success');

    $cashier->refresh();
    $oldPath = $cashier->avatar_path;
    expect($cashier->name)->toBe('Kasir Sore')
        ->and($cashier->phone)->toBe('+62 812 3456 7890')
        ->and($oldPath)->toStartWith("member-avatars/users/{$cashier->id}/");
    Storage::disk('local')->assertExists($oldPath);
    $photoResponse = $this->actingAs($this->owner)->get(route('store.members.photo', $cashier))->assertOk();
    expect($photoResponse->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
    $this->actingAs($cashier)->get(route('store.members.photo', $cashier))->assertForbidden();

    $this->actingAs($this->owner)
        ->post(route('store.members.update', $cashier), [
            'name' => 'Kasir Sore',
            'phone' => '',
            'avatar' => UploadedFile::fake()->image('avatar-kedua.jpg', 100, 100),
        ])->assertRedirect(route('store.members.index'));

    $cashier->refresh();
    expect($cashier->avatar_path)->not->toBe($oldPath)->and($cashier->phone)->toBeNull();
    Storage::disk('local')->assertMissing($oldPath);
    Storage::disk('local')->assertExists($cashier->avatar_path);
});

it('allows a scoped owner to set a temporary cashier password and revokes API tokens', function () {
    $cashier = makeMember($this->store, 'cashier');
    $cashier->createToken('perangkat-lama');

    $this->actingAs($this->owner)
        ->post(route('store.members.update', $cashier), [
            'name' => $cashier->name,
            'password' => 'password-baru-aman-123',
            'password_confirmation' => 'password-baru-aman-123',
            'current_password' => 'password',
        ])
        ->assertRedirect(route('store.members.index'));

    $cashier->refresh();
    expect(Hash::check('password-baru-aman-123', $cashier->password))->toBeTrue()
        ->and((bool) $cashier->must_change_password)->toBeTrue()
        ->and($cashier->tokens()->count())->toBe(0);
});

it('does not let an owner edit a cashier from another store or an owner account', function () {
    $otherStore = makeStore('Toko Lain');
    $otherCashier = makeMember($otherStore, 'cashier');
    $this->actingAs($this->owner)
        ->post(route('store.members.update', $otherCashier), ['name' => 'Terubah'])
        ->assertNotFound();
    $this->actingAs($this->owner)
        ->post(route('store.members.update', $this->owner), ['name' => 'Terubah'])
        ->assertForbidden();
    expect($otherCashier->fresh()->name)->not->toBe('Terubah')
        ->and($this->owner->fresh()->name)->not->toBe('Terubah');
});

it('rejects changes to a cashier who also belongs to another active store', function () {
    $cashier = makeMember($this->store, 'cashier');
    $otherStore = makeStore('Toko Kedua');
    $otherStore->users()->attach($cashier->id, ['role' => 'cashier']);

    $this->actingAs($this->owner)
        ->post(route('store.members.update', $cashier), [
            'name' => 'Terubah',
            'password' => 'password-baru-aman-123',
            'password_confirmation' => 'password-baru-aman-123',
            'current_password' => 'password',
        ])
        ->assertForbidden();

    expect($cashier->fresh()->name)->not->toBe('Terubah');
});

it('does not mutate cashier account or photo when owners current password is wrong', function () {
    Storage::fake('local');
    $cashier = makeMember($this->store, 'cashier');
    $originalPasswordHash = $cashier->password;
    $cashier->createToken('perangkat-lama');

    $this->actingAs($this->owner)
        ->from(route('store.members.index'))
        ->post(route('store.members.update', $cashier), [
            'name' => 'Nama Tidak Boleh Berubah',
            'phone' => '+62 812 0000 0000',
            'avatar' => UploadedFile::fake()->image('tidak-tersimpan.png', 90, 90),
            'password' => 'password-baru-aman-123',
            'password_confirmation' => 'password-baru-aman-123',
            'current_password' => 'salah-password-owner',
        ])
        ->assertRedirect(route('store.members.index'))
        ->assertSessionHasErrors('current_password');

    $cashier->refresh();
    expect($cashier->name)->not->toBe('Nama Tidak Boleh Berubah')
        ->and($cashier->phone)->toBeNull()
        ->and($cashier->avatar_path)->toBeNull()
        ->and($cashier->password)->toBe($originalPasswordHash)
        ->and((bool) $cashier->must_change_password)->toBeFalse()
        ->and($cashier->tokens()->count())->toBe(1);
    expect(Storage::disk('local')->allFiles('member-avatars'))->toBeEmpty();
});

it('rejects a stale owner password after another session changes it', function () {
    $cashier = makeMember($this->store, 'cashier');
    $this->actingAs($this->owner);

    DB::table('users')->where('id', $this->owner->id)->update([
        'password' => Hash::make('password-owner-terbaru-123'),
    ]);

    $this->post(route('store.members.update', $cashier), [
        'name' => 'Nama Tidak Berubah',
        'password' => 'password-kasir-baru-123',
        'password_confirmation' => 'password-kasir-baru-123',
        'current_password' => 'password',
    ])->assertSessionHasErrors('current_password');

    expect($cashier->fresh()->name)->not->toBe('Nama Tidak Berubah')
        ->and((bool) $cashier->must_change_password)->toBeFalse();
});

it('validates profile photo, phone and optional temporary password', function () {
    Storage::fake('local');
    $cashier = makeMember($this->store, 'cashier');
    $this->actingAs($this->owner)
        ->from(route('store.members.index'))
        ->post(route('store.members.update', $cashier), [
            'name' => $cashier->name,
            'phone' => 'abc<script>',
            'avatar' => UploadedFile::fake()->create('svg.svg', 10, 'image/svg+xml'),
            'password' => 'short',
            'password_confirmation' => 'different',
        ])
        ->assertRedirect(route('store.members.index'))
        ->assertSessionHasErrors(['phone', 'avatar', 'password']);
    expect($cashier->fresh()->avatar_path)->toBeNull();
});
