<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Storage::fake('local');
    $this->store = makeStore('Toko Absensi API');
    $this->store->update(['attendance_latitude' => -6.2, 'attendance_longitude' => 106.8, 'attendance_radius_m' => 100]);
    $this->cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($this->cashier);
});

function attendanceApiPayload(?string $key = null, float $latitude = -6.2): array
{
    return [
        'idempotency_key' => $key ?? (string) Str::uuid(),
        'latitude' => $latitude,
        'longitude' => 106.8,
        'accuracy_m' => 8.5,
        'device_recorded_at' => ms(),
        'selfie' => UploadedFile::fake()->image('selfie.jpg', 320, 320),
    ];
}

it('checks in, replays safely, reports current attendance and checks out with numeric GPS', function (): void {
    $checkInKey = (string) Str::uuid();
    $checkIn = attendanceApiPayload($checkInKey);
    $first = $this->post('/api/v1/attendance/check-in', $checkIn)->assertCreated()
        ->assertJsonPath('attendance.role_snapshot', 'cashier')
        ->assertJsonPath('attendance.check_in_verification_status', 'verified');

    expect($first->json('attendance.check_in_latitude'))->toBeFloat()
        ->and($first->json('attendance.check_in_accuracy_m'))->toBeFloat()
        ->and($first->json('attendance'))->not->toHaveKey('check_in_photo_path')
        ->and($first->json('attendance'))->not->toHaveKey('check_in_photo_sha256');

    $recordId = $first->json('attendance.id');
    $this->post('/api/v1/attendance/check-in', $checkIn)->assertOk()->assertJsonPath('attendance.id', $recordId);
    $this->getJson('/api/v1/attendance/current')->assertOk()->assertJsonPath('attendance.id', $recordId);
    $this->post('/api/v1/attendance/check-in', attendanceApiPayload())->assertStatus(409);

    $checkoutKey = (string) Str::uuid();
    $checkOut = attendanceApiPayload($checkoutKey);
    $this->post('/api/v1/attendance/check-out', $checkOut)->assertOk()
        ->assertJsonPath('attendance.id', $recordId)
        ->assertJsonPath('attendance.check_out_verification_status', 'verified');
    $this->post('/api/v1/attendance/check-out', $checkOut)->assertOk()->assertJsonPath('attendance.id', $recordId);
    $this->getJson('/api/v1/attendance/current')->assertOk()->assertJsonPath('attendance.id', $recordId);
    $this->assertDatabaseCount('attendance_records', 1);

    $record = DB::table('attendance_records')->where('id', $recordId)->first();
    Storage::disk('local')->assertExists($record->check_in_photo_path);
    Storage::disk('local')->assertExists($record->check_out_photo_path);
});

it('records attendance without treating missing store coordinates as verified', function (): void {
    $this->store->update(['attendance_latitude' => null, 'attendance_longitude' => null]);
    $this->post('/api/v1/attendance/check-in', attendanceApiPayload())
        ->assertCreated()->assertJsonPath('attendance.check_in_verification_status', 'location_unverified');
});

it('restricts attendance API to cashier and employee roles and validates photo and coordinates', function (): void {
    $owner = makeMember($this->store, 'owner');
    Sanctum::actingAs($owner);
    $this->getJson('/api/v1/attendance/current')->assertForbidden();

    Sanctum::actingAs($this->cashier);
    $invalid = attendanceApiPayload();
    $invalid['latitude'] = 91;
    $this->post('/api/v1/attendance/check-in', $invalid)->assertUnprocessable();

    $invalid = attendanceApiPayload();
    $invalid['selfie'] = UploadedFile::fake()->create('not-image.txt', 1, 'text/plain');
    $this->post('/api/v1/attendance/check-in', $invalid)->assertUnprocessable();
    $this->assertDatabaseCount('attendance_records', 0);
});
