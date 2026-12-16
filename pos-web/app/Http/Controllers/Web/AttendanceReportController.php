<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Support\StoreContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AttendanceReportController extends Controller
{
    public function index(Request $request): Response
    {
        $store = $this->authorizedStore($request);
        $today = CarbonImmutable::now((string) config('app.timezone_display', 'Asia/Jakarta'))->toDateString();
        $defaultFrom = CarbonImmutable::parse($today)->subDays(29)->toDateString();
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:verified,outside_geofence,low_accuracy,location_unverified'],
        ]);
        $filters = [
            'from' => $filters['from'] ?? $defaultFrom,
            'to' => $filters['to'] ?? $today,
            'employee_id' => $filters['employee_id'] ?? '',
            'status' => $filters['status'] ?? '',
        ];

        $query = DB::table('attendance_records as attendance')
            ->where('attendance.store_id', $store->id)
            ->whereBetween('attendance.work_date', [$filters['from'], $filters['to']])
            ->when($filters['employee_id'] !== '', fn ($q) => $q->where('attendance.user_id', $filters['employee_id']))
            ->when($filters['status'] !== '', fn ($q) => $q->where(function ($statusQuery) use ($filters): void {
                $statusQuery->where('attendance.check_in_verification_status', $filters['status'])
                    ->orWhere('attendance.check_out_verification_status', $filters['status']);
            }))
            ->select([
                'attendance.id', 'attendance.user_id', 'attendance.work_date',
                'attendance.check_in_at', 'attendance.check_out_at',
                'attendance.check_in_latitude', 'attendance.check_in_longitude',
                'attendance.check_in_accuracy_m', 'attendance.check_in_distance_m',
                'attendance.check_in_verification_status', 'attendance.check_in_photo_path',
                'attendance.check_out_latitude', 'attendance.check_out_longitude',
                'attendance.check_out_accuracy_m', 'attendance.check_out_distance_m',
                'attendance.check_out_verification_status', 'attendance.check_out_photo_path',
                'attendance.employee_name_snapshot', 'attendance.role_snapshot',
            ])
            ->orderByDesc('attendance.work_date')
            ->orderByDesc('attendance.check_in_at');

        $records = $query->paginate(30)->withQueryString()->through(function (object $row): array {
            return [
                'id' => (string) $row->id,
                'employee_id' => $row->user_id === null ? null : (int) $row->user_id,
                'employee_name' => (string) $row->employee_name_snapshot,
                'employee_role' => (string) $row->role_snapshot,
                'work_date' => (string) $row->work_date,
                'check_in_at' => $this->epochMs($row->check_in_at),
                'check_out_at' => $this->epochMs($row->check_out_at),
                'check_in_latitude' => $row->check_in_latitude,
                'check_in_longitude' => $row->check_in_longitude,
                'check_in_accuracy_m' => $row->check_in_accuracy_m,
                'check_in_distance_m' => $row->check_in_distance_m,
                'check_in_status' => $row->check_in_verification_status,
                'check_out_latitude' => $row->check_out_latitude,
                'check_out_longitude' => $row->check_out_longitude,
                'check_out_accuracy_m' => $row->check_out_accuracy_m,
                'check_out_distance_m' => $row->check_out_distance_m,
                'check_out_status' => $row->check_out_verification_status,
                'check_in_photo_url' => $row->check_in_photo_path
                    ? route('attendance.photo', ['attendance' => $row->id, 'event' => 'check-in'])
                    : null,
                'check_out_photo_url' => $row->check_out_photo_path
                    ? route('attendance.photo', ['attendance' => $row->id, 'event' => 'check-out'])
                    : null,
            ];
        });

        $members = $store->users()
            ->wherePivotIn('role', ['cashier', 'employee'])
            ->whereNull('users.deactivated_at')
            ->orderBy('users.name')
            ->get(['users.id', 'users.name'])
            ->map(fn ($user): array => ['id' => (int) $user->id, 'name' => $user->name]);

        return Inertia::render('Reports/Attendance', [
            'store' => ['id' => (int) $store->id, 'name' => $store->name],
            'records' => $records,
            'members' => $members,
            'filters' => $filters,
            'status_options' => [
                ['value' => 'verified', 'label' => 'Dalam radius'],
                ['value' => 'outside_geofence', 'label' => 'Di luar radius'],
                ['value' => 'low_accuracy', 'label' => 'Akurasi rendah'],
                ['value' => 'location_unverified', 'label' => 'Lokasi belum terverifikasi'],
            ],
        ]);
    }

    public function photo(Request $request, string $attendance, string $event): BinaryFileResponse
    {
        $store = $this->authorizedStore($request);
        abort_unless(in_array($event, ['check-in', 'check-out'], true), 404);

        $row = DB::table('attendance_records')
            ->where('id', $attendance)
            ->where('store_id', $store->id)
            ->first(['id', 'check_in_photo_path', 'check_out_photo_path']);
        abort_if($row === null, 404);

        $path = $event === 'check-in' ? $row->check_in_photo_path : $row->check_out_photo_path;
        $prefix = "attendance/stores/{$store->id}/{$row->id}/";
        $fileName = is_string($path) ? substr($path, strlen($prefix)) : '';
        $expectedName = $event === 'check-in' ? '/^checkin\.(jpg|png|webp)$/' : '/^checkout\.(jpg|png|webp)$/';
        abort_unless(is_string($path) && str_starts_with($path, $prefix)
            && preg_match($expectedName, $fileName) === 1, 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        $response = response()->file($disk->path($path), [
            'Content-Type' => $disk->mimeType($path) ?: 'image/webp',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    private function authorizedStore(Request $request): Store
    {
        $store = StoreContext::get() ?? abort(403, 'Tidak ada outlet aktif.');
        $user = $request->user();
        abort_unless($user !== null && $user->can('attendance.manage'), 403);
        abort_unless($store->users()->whereKey($user->id)->wherePivot('role', 'owner')->exists(), 403);

        return $store;
    }

    private function epochMs(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
