<?php

use App\Http\Middleware\EnsureSuperadmin;
use App\Http\Middleware\RecordPlatformAdminActivity;
use App\Models\PlatformAdminActivity;
use App\Models\User;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware(['web', 'auth', EnsureSuperadmin::class, RecordPlatformAdminActivity::class])
        ->put('/_test/admin-audit/{user}', fn (User $user) => response()->json(['id' => $user->id]))
        ->name('admin.test.activity.update');

    Route::middleware(['web', 'auth', EnsureSuperadmin::class, RecordPlatformAdminActivity::class])
        ->get('/_test/admin-audit', fn () => response()->json(['ok' => true]))
        ->name('admin.test.activity.index');

    Route::middleware(['web', 'auth', EnsureSuperadmin::class, RecordPlatformAdminActivity::class])
        ->post('/_test/admin-audit-failure', fn () => response()->json(['error' => 'invalid'], 422))
        ->name('admin.test.activity.failure');

    Route::middleware(['web', 'auth', EnsureSuperadmin::class, RecordPlatformAdminActivity::class])
        ->post('/_test/admin-audit-redirect-failure', fn () => redirect('/')->with('error', 'Action gagal.'))
        ->name('admin.test.activity.redirect-failure');
});

it('records successful superadmin mutations with safe actor and subject metadata', function () {
    $superadmin = makeSuperadmin();
    $subject = User::factory()->create(['email' => 'private-subject@example.test']);

    $this->actingAs($superadmin)
        ->put('/_test/admin-audit/'.$subject->id)
        ->assertOk();

    $activity = PlatformAdminActivity::query()->sole();

    expect($activity->actor_user_id)->toBe($superadmin->id)
        ->and($activity->route_name)->toBe('admin.test.activity.update')
        ->and($activity->activity_type)->toBe('mutation')
        ->and($activity->http_method)->toBe('PUT')
        ->and($activity->subject_type)->toBe('user')
        ->and($activity->subject_id)->toBe((string) $subject->id)
        ->and($activity->response_status)->toBe(200)
        ->and($activity->occurred_at)->not->toBeNull();

    expect($activity->getAttributes())->not->toHaveKey('request_body')
        ->and($activity->getAttributes())->not->toHaveKey('ip_address');
});

it('does not record reads, failed mutations, or requests from non-superadmins', function () {
    $superadmin = makeSuperadmin();
    $owner = User::factory()->create();

    $this->actingAs($superadmin)
        ->get('/_test/admin-audit')
        ->assertOk();
    $this->actingAs($superadmin)
        ->post('/_test/admin-audit-failure')
        ->assertUnprocessable();
    $this->actingAs($superadmin)
        ->post('/_test/admin-audit-redirect-failure')
        ->assertRedirect('/');
    $this->actingAs($owner)
        ->put('/_test/admin-audit/'.$owner->id)
        ->assertForbidden();

    expect(PlatformAdminActivity::query()->count())->toBe(0);
});

it('keeps platform activity records append-only', function () {
    $superadmin = makeSuperadmin();

    $activity = PlatformAdminActivity::query()->create([
        'actor_user_id' => $superadmin->id,
        'route_name' => 'admin.test.activity.update',
        'http_method' => 'PUT',
        'response_status' => 200,
        'occurred_at' => now(),
    ]);

    expect(fn () => $activity->update(['route_name' => 'admin.changed']))
        ->toThrow(LogicException::class);
    expect(fn () => $activity->delete())
        ->toThrow(LogicException::class);
});
