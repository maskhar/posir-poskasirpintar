<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    Storage::fake('local');
    $this->store = makeStore('Toko Absensi');
    $this->owner = makeMember($this->store, 'owner');
    $this->store->update(['owner_id' => $this->owner->id]);
    $this->cashier = makeMember($this->store, 'cashier');
});

function attendanceReportRow(string $id, int $storeId, int $userId, string $photoPath): void
{
    DB::table('attendance_records')->insert([
        'id' => $id,
        'store_id' => $storeId,
        'user_id' => $userId,
        'employee_name_snapshot' => 'Anggota Uji',
        'role_snapshot' => 'cashier',
        'work_date' => '2026-12-16',
        'check_in_at' => ms(),
        'check_in_latitude' => -6.2,
        'check_in_longitude' => 106.8,
        'check_in_accuracy_m' => 8,
        'check_in_distance_m' => 42,
        'check_in_verification_status' => 'verified',
        'check_in_device_recorded_at' => ms(),
        'check_in_photo_path' => $photoPath,
        'check_in_photo_sha256' => hash('sha256', 'selfie'),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('shows only active outlet attendance and scoped member filters to owner', function (): void {
    $otherStore = makeStore('Outlet Lain');
    $otherOwner = makeMember($otherStore, 'owner');
    $otherStore->update(['owner_id' => $otherOwner->id]);
    $otherMember = makeMember($otherStore, 'cashier');

    $photoPath = "attendance/stores/{$this->store->id}/attendance-report-row/checkin.webp";
    attendanceReportRow('attendance-report-row', (int) $this->store->id, (int) $this->cashier->id, $photoPath);
    attendanceReportRow('attendance-other-store', (int) $otherStore->id, (int) $otherMember->id, "attendance/stores/{$otherStore->id}/attendance-other-store/checkin.webp");

    $this->actingAs($this->owner)
        ->get(route('reports.attendance', ['from' => '2026-12-16', 'to' => '2026-12-16']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Reports/Attendance')
            ->where('records.total', 1)
            ->where('records.data.0.id', 'attendance-report-row')
            ->where('records.data.0.employee_name', 'Anggota Uji')
            ->where('records.data.0.check_in_status', 'verified')
            ->where('records.data.0.check_in_distance_m', 42)
            ->where('members', fn ($members) => collect($members)->pluck('id')->all() === [$this->cashier->id])
        );
});

it('streams private selfie only to owner for the active outlet', function (): void {
    $photoPath = "attendance/stores/{$this->store->id}/attendance-private-photo/checkin.webp";
    Storage::disk('local')->put($photoPath, 'private-selfie');
    attendanceReportRow('attendance-private-photo', (int) $this->store->id, (int) $this->cashier->id, $photoPath);

    $response = $this->actingAs($this->owner)
        ->get(route('attendance.photo', ['attendance' => 'attendance-private-photo', 'event' => 'check-in']))
        ->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');

    $this->actingAs($this->cashier)
        ->get(route('attendance.photo', ['attendance' => 'attendance-private-photo', 'event' => 'check-in']))
        ->assertForbidden();

    $this->actingAs($this->owner)
        ->get(route('attendance.photo', ['attendance' => 'attendance-private-photo', 'event' => 'check-out']))
        ->assertNotFound();
});
