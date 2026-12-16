<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\Store;
use App\Support\StoreContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\File;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'onboarding_complete', 'store', 'permission:attendance.self'])]
class AttendanceController extends Controller
{
    private const MAX_ACCURACY_METERS = 50;

    #[Get('attendance/current')]
    public function current(Request $request): JsonResponse
    {
        $user = $request->user();
        $storeId = (int) StoreContext::id();
        $today = now()->toDateString();

        $record = AttendanceRecord::query()
            ->where('store_id', $storeId)
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query->whereNull('check_out_at')->orWhere('work_date', $today))
            ->orderByRaw('CASE WHEN check_out_at IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('work_date')
            ->orderByDesc('check_in_at')
            ->first();

        return response()->json(['attendance' => $record === null ? null : $this->payload($record)]);
    }

    #[Post('attendance/check-in')]
    public function checkIn(Request $request): JsonResponse
    {
        $data = $this->validateEvent($request);
        $user = $request->user();
        $storeId = (int) StoreContext::id();
        $store = $this->activeStore($storeId);
        $role = $this->attendanceRole($user, $storeId);
        $photo = $data['selfie'];
        $photoHash = hash_file('sha256', $photo->getRealPath());
        abort_unless(is_string($photoHash), 422, 'Selfie tidak dapat dibaca. Ambil ulang foto.');
        $requestHash = $this->requestHash($data, $photoHash);

        $prior = AttendanceRecord::query()
            ->where('store_id', $storeId)->where('user_id', $user->id)
            ->where('check_in_idempotency_key', $data['idempotency_key'])->first();
        if ($prior !== null) {
            abort_unless(hash_equals((string) $prior->check_in_request_hash, $requestHash), 409,
                'Kunci permintaan check-in sudah dipakai untuk data berbeda.');

            return response()->json(['attendance' => $this->payload($prior)]);
        }

        $today = now()->toDateString();
        abort_if(AttendanceRecord::query()->where('store_id', $storeId)->where('user_id', $user->id)
            ->whereNull('check_out_at')->exists(), 409, 'Sesi absensi sebelumnya belum check-out.');
        abort_if(AttendanceRecord::query()->where('store_id', $storeId)->where('user_id', $user->id)
            ->whereDate('work_date', $today)->exists(), 409, 'Absensi hari ini sudah tercatat.');

        $id = (string) Str::uuid();
        $path = $this->photoPath($storeId, $id, 'checkin', $photo);
        $this->storePhoto($path, $photo);

        try {
            $record = DB::transaction(function () use ($data, $user, $store, $storeId, $role, $id, $path, $photoHash, $requestHash, $today): AttendanceRecord {
                $this->assertStoreActiveForWrite($storeId);
                abort_if(AttendanceRecord::query()->where('store_id', $storeId)->where('user_id', $user->id)
                    ->whereNull('check_out_at')->exists(), 409, 'Sesi absensi sebelumnya belum check-out.');
                abort_if(AttendanceRecord::query()->where('store_id', $storeId)->where('user_id', $user->id)
                    ->whereDate('work_date', $today)->exists(), 409, 'Absensi hari ini sudah tercatat.');

                return AttendanceRecord::query()->create([
                    'id' => $id,
                    'store_id' => $storeId,
                    'user_id' => $user->id,
                    'employee_name_snapshot' => $user->name,
                    'role_snapshot' => $role,
                    'work_date' => $today,
                    'check_in_at' => now()->getTimestampMs(),
                    'check_in_latitude' => $data['latitude'],
                    'check_in_longitude' => $data['longitude'],
                    'check_in_accuracy_m' => $data['accuracy_m'],
                    'check_in_distance_m' => $this->distanceToStore($store, (float) $data['latitude'], (float) $data['longitude']),
                    'check_in_verification_status' => $this->verificationStatus($store, (float) $data['latitude'], (float) $data['longitude'], (float) $data['accuracy_m']),
                    'check_in_device_recorded_at' => $data['device_recorded_at'] ?? null,
                    'check_in_idempotency_key' => $data['idempotency_key'],
                    'check_in_request_hash' => $requestHash,
                    'check_in_photo_path' => $path,
                    'check_in_photo_sha256' => $photoHash,
                ]);
            });
        } catch (UniqueConstraintViolationException $exception) {
            Storage::disk('local')->delete($path);
            $prior = AttendanceRecord::query()->where('store_id', $storeId)->where('user_id', $user->id)
                ->where('check_in_idempotency_key', $data['idempotency_key'])->first();
            if ($prior !== null && hash_equals((string) $prior->check_in_request_hash, $requestHash)) {
                return response()->json(['attendance' => $this->payload($prior)]);
            }
            throw $exception;
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return response()->json(['attendance' => $this->payload($record)], 201);
    }

    #[Post('attendance/check-out')]
    public function checkOut(Request $request): JsonResponse
    {
        $data = $this->validateEvent($request);
        $user = $request->user();
        $storeId = (int) StoreContext::id();
        $store = $this->activeStore($storeId);
        $this->attendanceRole($user, $storeId);
        $photo = $data['selfie'];
        $photoHash = hash_file('sha256', $photo->getRealPath());
        abort_unless(is_string($photoHash), 422, 'Selfie tidak dapat dibaca. Ambil ulang foto.');
        $requestHash = $this->requestHash($data, $photoHash);

        $prior = AttendanceRecord::query()
            ->where('store_id', $storeId)->where('user_id', $user->id)
            ->where('check_out_idempotency_key', $data['idempotency_key'])->first();
        if ($prior !== null) {
            abort_unless(hash_equals((string) $prior->check_out_request_hash, $requestHash), 409,
                'Kunci permintaan check-out sudah dipakai untuk data berbeda.');

            return response()->json(['attendance' => $this->payload($prior)]);
        }

        $record = AttendanceRecord::query()->where('store_id', $storeId)->where('user_id', $user->id)
            ->whereNull('check_out_at')->orderByDesc('check_in_at')->first();
        abort_if($record === null, 409, 'Tidak ada sesi absensi aktif untuk ditutup.');

        $path = $this->photoPath($storeId, (string) $record->id, 'checkout', $photo);
        $this->storePhoto($path, $photo);

        try {
            DB::transaction(function () use ($data, $user, $store, $storeId, $record, $path, $photoHash, $requestHash): void {
                $this->assertStoreActiveForWrite($storeId);
                $locked = AttendanceRecord::query()->whereKey($record->id)->where('store_id', $storeId)
                    ->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
                abort_if($locked->check_out_at !== null, 409, 'Sesi absensi sudah ditutup.');

                $locked->forceFill([
                    'check_out_at' => now()->getTimestampMs(),
                    'check_out_latitude' => $data['latitude'],
                    'check_out_longitude' => $data['longitude'],
                    'check_out_accuracy_m' => $data['accuracy_m'],
                    'check_out_distance_m' => $this->distanceToStore($store, (float) $data['latitude'], (float) $data['longitude']),
                    'check_out_verification_status' => $this->verificationStatus($store, (float) $data['latitude'], (float) $data['longitude'], (float) $data['accuracy_m']),
                    'check_out_device_recorded_at' => $data['device_recorded_at'] ?? null,
                    'check_out_idempotency_key' => $data['idempotency_key'],
                    'check_out_request_hash' => $requestHash,
                    'check_out_photo_path' => $path,
                    'check_out_photo_sha256' => $photoHash,
                ])->save();
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return response()->json(['attendance' => $this->payload($record->fresh())]);
    }

    /** @return array<string,mixed> */
    private function validateEvent(Request $request): array
    {
        return $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['required', 'numeric', 'min:0', 'max:100000'],
            'device_recorded_at' => ['nullable', 'integer', 'min:0', 'max:9999999999999'],
            'selfie' => ['required', File::image()->types(['jpeg', 'png', 'webp'])->max(5120)],
        ]);
    }

    private function activeStore(int $storeId): Store
    {
        $store = Store::query()->whereKey($storeId)->whereNull('archived_at')->firstOrFail();
        abort_unless($store->users()->whereKey(request()->user()->id)->exists(), 403, 'Bukan anggota outlet aktif.');

        return $store;
    }

    private function attendanceRole($user, int $storeId): string
    {
        $membership = $user->stores()->whereKey($storeId)->first();
        abort_unless($membership !== null && in_array($membership->pivot->role, ['cashier', 'employee'], true), 403,
            'Fitur absensi hanya tersedia untuk Kasir dan Karyawan.');

        return (string) $membership->pivot->role;
    }

    private function assertStoreActiveForWrite(int $storeId): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::table('stores')->where('id', $storeId)->update(['archived_at' => DB::raw('archived_at')]);
            $active = DB::table('stores')->where('id', $storeId)->whereNull('archived_at')->exists();
        } else {
            $active = DB::table('stores')->where('id', $storeId)->whereNull('archived_at')->lockForUpdate()->first() !== null;
        }
        abort_unless($active, 403, 'Outlet tidak aktif dan tidak menerima absensi.');
    }

    private function verificationStatus(Store $store, float $latitude, float $longitude, float $accuracy): string
    {
        if ($store->attendance_latitude === null || $store->attendance_longitude === null) {
            return 'location_unverified';
        }
        if ($accuracy > self::MAX_ACCURACY_METERS) {
            return 'low_accuracy';
        }
        if ($this->distanceToStore($store, $latitude, $longitude) > (int) $store->attendance_radius_m) {
            return 'outside_geofence';
        }

        return 'verified';
    }

    private function distanceToStore(Store $store, float $latitude, float $longitude): ?float
    {
        if ($store->attendance_latitude === null || $store->attendance_longitude === null) {
            return null;
        }

        $lat1 = deg2rad((float) $store->attendance_latitude);
        $lat2 = deg2rad($latitude);
        $deltaLat = deg2rad($latitude - (float) $store->attendance_latitude);
        $deltaLon = deg2rad($longitude - (float) $store->attendance_longitude);
        $a = sin($deltaLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($deltaLon / 2) ** 2;

        return round(6_371_000 * 2 * atan2(sqrt($a), sqrt(1 - $a)), 2);
    }

    /** @param array<string,mixed> $data */
    private function requestHash(array $data, string $photoHash): string
    {
        return hash('sha256', json_encode([
            'latitude' => (float) $data['latitude'],
            'longitude' => (float) $data['longitude'],
            'accuracy_m' => (float) $data['accuracy_m'],
            'device_recorded_at' => isset($data['device_recorded_at']) ? (int) $data['device_recorded_at'] : null,
            'selfie_sha256' => $photoHash,
        ], JSON_THROW_ON_ERROR));
    }

    private function photoPath(int $storeId, string $recordId, string $event, mixed $photo): string
    {
        $extension = match ($photo->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => abort(422, 'Jenis selfie tidak didukung.'),
        };

        return "attendance/stores/{$storeId}/{$recordId}/{$event}.{$extension}";
    }

    private function storePhoto(string $path, mixed $photo): void
    {
        abort_unless(Storage::disk('local')->putFileAs(dirname($path), $photo, basename($path)) !== false,
            500, 'Gagal menyimpan selfie absensi. Coba lagi.');
    }

    /** @return array<string,mixed> */
    private function payload(AttendanceRecord $record): array
    {
        return $record->only([
            'id', 'store_id', 'user_id', 'employee_name_snapshot', 'role_snapshot', 'work_date',
            'check_in_at', 'check_in_latitude', 'check_in_longitude', 'check_in_accuracy_m',
            'check_in_distance_m', 'check_in_verification_status', 'check_out_at', 'check_out_latitude',
            'check_out_longitude', 'check_out_accuracy_m', 'check_out_distance_m',
            'check_out_verification_status', 'created_at', 'updated_at',
        ]);
    }
}
