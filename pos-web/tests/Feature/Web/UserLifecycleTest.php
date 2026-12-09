<?php

use App\Models\Store;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

it('blocks deactivation of owner with stores, current actor, and cashier with membership', function () {
    $admin = makeSuperadmin();
    $owner = User::factory()->create();
    $store = Store::factory()->create(['owner_id' => $owner->id]);
    $cashier = User::factory()->create();
    $cashier->stores()->attach($store->id, ['role' => 'cashier']);

    foreach ([$admin, $owner, $cashier] as $target) {
        $this->actingAs($admin)->post(route('admin.users.status', $target), ['active' => false])->assertRedirect();
        expect($target->fresh()->isActive())->toBeTrue();
    }
});

it('deactivates detached users and revokes their API tokens', function () {
    $admin = makeSuperadmin();
    $user = User::factory()->create();
    $token = $user->createToken('mobile');

    $this->actingAs($admin)->post(route('admin.users.status', $user), ['active' => false])->assertRedirect();
    expect($user->fresh()->isActive())->toBeFalse();
    expect($user->tokens()->count())->toBe(0);
    // actingAs() menahan guard web di proses test; hapus sebelum memeriksa token Android.
    $this->app['auth']->forgetGuards();
    $this->withToken($token->plainTextToken)->getJson('/api/v1/stores')->assertStatus(401);
    $this->actingAs($admin)->post(route('admin.users.status', $user), ['active' => true])->assertRedirect();
    expect($user->fresh()->isActive())->toBeTrue();
});

it('keeps at least one active platform administrator when status changes', function () {
    $admin = makeSuperadmin();
    $secondAdmin = makeSuperadmin();

    $this->actingAs($admin)
        ->post(route('admin.users.status', $secondAdmin), ['active' => false])
        ->assertRedirect();

    expect($admin->fresh()->isActive())->toBeTrue();
    expect($secondAdmin->fresh()->isActive())->toBeFalse();

    $this->actingAs($admin)
        ->post(route('admin.users.status', $admin), ['active' => false])
        ->assertRedirect()
        ->assertSessionHas('error', 'Akun sendiri tidak bisa dinonaktifkan dari sini.');

    expect($admin->fresh()->isActive())->toBeTrue();
});

it('allows deactivation while preserving memberships in archived stores for audit', function () {
    $admin = makeSuperadmin();
    $owner = User::factory()->create();
    $store = Store::factory()->create(['owner_id' => $owner->id, 'archived_at' => now()]);
    $owner->stores()->attach($store->id, ['role' => 'owner']);
    $cashier = User::factory()->create();
    $cashier->stores()->attach($store->id, ['role' => 'cashier']);

    foreach ([$owner, $cashier] as $user) {
        $this->actingAs($admin)->post(route('admin.users.status', $user), ['active' => false])->assertRedirect();
        expect($user->fresh()->isActive())->toBeFalse();
        expect($user->stores()->whereKey($store->id)->exists())->toBeTrue();
    }
});

it('sends one-time broker password reset link and resets password', function () {
    Notification::fake();
    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp.transport' => 'smtp',
        'mail.mailers.smtp.host' => 'smtp.example.test',
        'mail.mailers.smtp.port' => 587,
        'mail.mailers.smtp.username' => 'test-user',
        'mail.mailers.smtp.password' => 'test-password',
        'mail.from.address' => 'noreply@carubra.test',
    ]);
    $admin = makeSuperadmin();
    $user = User::factory()->create();

    $this->actingAs($admin)
        ->post(route('admin.users.password-reset', $user))
        ->assertRedirect()
        ->assertSessionHas('success', "Permintaan tautan reset dikirim ke penyedia email untuk {$user->email}.");
    Notification::assertSentTo($user, ResetPassword::class);
    $token = Password::createToken($user);
    $this->post(route('password.update'), [
        'email' => $user->email,
        'token' => $token,
        'password' => 'password-baru-aman-123',
        'password_confirmation' => 'password-baru-aman-123',
    ])->assertRedirect(route('login'));
    expect(Hash::check('password-baru-aman-123', $user->fresh()->password))->toBeTrue();
    $this->post(route('password.update'), [
        'email' => $user->email,
        'token' => $token,
        'password' => 'password-lain-aman-123',
        'password_confirmation' => 'password-lain-aman-123',
    ])->assertSessionHasErrors('email');
});

it('does not claim reset email was sent when mailer only logs messages', function () {
    Notification::fake();
    config([
        'mail.default' => 'log',
        'mail.from.address' => 'noreply@carubra.test',
    ]);
    $admin = makeSuperadmin();
    $user = User::factory()->create();

    $this->actingAs($admin)
        ->post(route('admin.users.password-reset', $user))
        ->assertRedirect()
        ->assertSessionHas('error', 'Email reset password belum aktif. Konfigurasikan SMTP dan alamat pengirim terlebih dahulu.');

    Notification::assertNothingSent();
});

it('lets a superadmin set a temporary password after proving their current password', function () {
    $admin = makeSuperadmin();
    $admin->forceFill(['password' => 'password-admin-aman-123'])->save();
    $user = User::factory()->create(['password' => 'password-lama-aman-123']);
    $user->createToken('old-device');

    $this->actingAs($admin)->post(route('admin.users.password-temporary', $user), [
        'current_password' => 'salah',
        'password' => 'password-sementara-aman-123',
        'password_confirmation' => 'password-sementara-aman-123',
    ])->assertSessionHasErrors('current_password');
    expect($user->fresh()->must_change_password)->toBeFalse();

    $this->actingAs($admin)->post(route('admin.users.password-temporary', $user), [
        'current_password' => 'password-admin-aman-123',
        'password' => 'password-sementara-aman-123',
        'password_confirmation' => 'password-sementara-aman-123',
    ])->assertRedirect()->assertSessionHas('success');

    expect($user->fresh()->must_change_password)->toBeTrue()
        ->and(Hash::check('password-sementara-aman-123', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);

    $this->actingAs($admin)->post(route('admin.users.password-temporary', $admin), [
        'current_password' => 'password-admin-aman-123',
        'password' => 'password-dirinya-aman-123',
        'password_confirmation' => 'password-dirinya-aman-123',
    ])->assertSessionHas('error', 'Password sendiri harus diubah melalui menu Ubah password.');
    expect(Hash::check('password-admin-aman-123', $admin->fresh()->password))->toBeTrue();
});

it('rejects a stale superadmin password after another session changes it', function () {
    $admin = makeSuperadmin();
    $admin->forceFill(['password' => 'password-admin-lama-123'])->save();
    $user = User::factory()->create();
    $this->actingAs($admin);

    DB::table('users')->where('id', $admin->id)->update([
        'password' => Hash::make('password-admin-terbaru-123'),
    ]);

    $this->post(route('admin.users.password-temporary', $user), [
        'current_password' => 'password-admin-lama-123',
        'password' => 'password-sementara-aman-123',
        'password_confirmation' => 'password-sementara-aman-123',
    ])->assertSessionHasErrors('current_password');

    expect($user->fresh()->must_change_password)->toBeFalse();
});

it('forces a user to replace a temporary password before using the web dashboard', function () {
    $store = makeStore('Akun Password Sementara');
    $user = makeMember($store, 'owner');
    $user->forceFill([
        'email' => 'pemilik-temp@carubra.test',
        'password' => 'password-sementara-aman-123',
        'must_change_password' => true,
    ])->save();

    $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password-sementara-aman-123',
    ])->assertRedirect(route('account.password.edit'));
    $this->get(route('dashboard'))->assertRedirect(route('account.password.edit'));
    $this->get(route('account.password.edit'))->assertOk();
    $this->put(route('account.password.update'), [
        'current_password' => 'password-sementara-aman-123',
        'password' => 'password-baru-aman-123',
        'password_confirmation' => 'password-baru-aman-123',
    ])->assertRedirect();
    expect($user->fresh()->must_change_password)->toBeFalse();
    $this->get(route('dashboard'))->assertOk();
});

it('restricts an Android token until a temporary password is replaced through the API', function () {
    $user = User::factory()->create([
        'email' => 'cashier-temp@carubra.test',
        'password' => 'password-sementara-aman-123',
        'must_change_password' => true,
    ]);

    $oldToken = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'password-sementara-aman-123',
    ])->assertOk()->assertJsonPath('user.must_change_password', true)->json('token');

    $this->withToken($oldToken)->getJson('/api/v1/auth/me')
        ->assertForbidden()->assertJsonPath('code', 'password_change_required');
    $this->withToken($oldToken)->postJson('/api/v1/auth/password', [
        'current_password' => 'salah',
        'password' => 'password-baru-aman-123',
        'password_confirmation' => 'password-baru-aman-123',
    ])->assertUnprocessable()->assertJsonValidationErrorFor('current_password');

    $newToken = $this->withToken($oldToken)->postJson('/api/v1/auth/password', [
        'current_password' => 'password-sementara-aman-123',
        'password' => 'password-baru-aman-123',
        'password_confirmation' => 'password-baru-aman-123',
    ])->assertOk()->assertJsonPath('user.must_change_password', false)->json('token');

    expect($user->fresh()->must_change_password)->toBeFalse()
        ->and(Hash::check('password-baru-aman-123', $user->fresh()->password))->toBeTrue();
    $this->app['auth']->forgetGuards();
    $this->withToken($oldToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
    $this->app['auth']->forgetGuards();
    $this->withToken($newToken)->getJson('/api/v1/auth/me')->assertOk();
});

it('requires current password for self-service password change', function () {
    $user = User::factory()->create(['password' => 'password-lama-aman-123']);
    $this->actingAs($user)->put(route('account.password.update'), [
        'current_password' => 'salah',
        'password' => 'password-baru-aman-123',
        'password_confirmation' => 'password-baru-aman-123',
    ])->assertSessionHasErrors('current_password');
    $this->actingAs($user)->put(route('account.password.update'), [
        'current_password' => 'password-lama-aman-123',
        'password' => 'password-baru-aman-123',
        'password_confirmation' => 'password-baru-aman-123',
    ])->assertRedirect();
    expect(Hash::check('password-baru-aman-123', $user->fresh()->password))->toBeTrue();
});
