<?php

namespace App\Http\Controllers\Web;

use App\Actions\Store\RotateStore;
use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class StoreLifecycleController extends Controller
{
    public function impact(RotateStore $rotate): JsonResponse
    {
        $store = $this->currentStore();
        $this->authorize('update', $store);

        $counts = $rotate->impact($store);
        $attendancePhotos = Storage::disk('local')->allFiles("attendance/stores/{$store->id}");
        $attendancePhotoBytes = 0;
        foreach ($attendancePhotos as $photo) {
            $attendancePhotoBytes += Storage::disk('local')->size($photo);
        }

        return response()->json([
            'store_id' => (int) $store->id,
            'store_name' => $store->name,
            'counts' => $counts,
            'private_attendance_photos' => ['files' => count($attendancePhotos), 'bytes' => $attendancePhotoBytes],
            'impact_hash' => $rotate->impactHash($counts),
            'warning' => 'Tindakan membuat ID outlet lama tidak menerima sinkronisasi lagi. Pastikan perangkat sudah online dan antrean transaksi tersinkron sebelum melanjutkan.',
            'backup_warning' => 'Backup harus disimpan di luar sistem ini. Nomor referensi hanya dicatat, bukan diverifikasi otomatis.',
        ]);
    }

    public function reportReset(Request $request, RotateStore $rotate): RedirectResponse
    {
        return $this->run($request, $rotate, 'report_reset', 'LAPORAN');
    }

    public function hardReset(Request $request, RotateStore $rotate): RedirectResponse
    {
        return $this->run($request, $rotate, 'hard_reset', 'RESET');
    }

    public function deletePermanent(Request $request, RotateStore $rotate): RedirectResponse
    {
        $store = $this->currentStore();
        $ownedStores = $request->user()->stores()
            ->wherePivot('role', 'owner')->whereNull('stores.archived_at')->count();
        abort_if($ownedStores <= 1, 422,
            'Outlet terakhir tidak bisa dihapus dari akun ini. Hubungi Superadmin untuk menghapus akun atau pulihkan akses terlebih dahulu.');

        return $this->run($request, $rotate, 'delete', 'HAPUS', $store);
    }

    private function run(
        Request $request,
        RotateStore $rotate,
        string $mode,
        string $verb,
        ?Store $store = null,
    ): RedirectResponse {
        $store ??= $this->currentStore();
        $this->authorize('update', $store);
        abort_unless((bool) config('store_lifecycle.destructive_enabled'), 503,
            'Pengelolaan data outlet dinonaktifkan sampai backup diverifikasi oleh operator.');

        $data = $request->validate([
            'confirmation_name' => ['required', 'string', 'max:255'],
            'confirmation_phrase' => ['required', 'string', 'max:80'],
            'password' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'backup_reference' => ['required', 'string', 'min:8', 'max:255'],
            'acknowledge_irreversible' => ['required', 'accepted'],
            'impact_hash' => ['required', 'string', 'size:64'],
        ]);

        if (! hash_equals($store->name, trim($data['confirmation_name']))) {
            throw ValidationException::withMessages([
                'confirmation_name' => 'Nama outlet harus sama persis dengan nama outlet yang tampil.',
            ]);
        }
        if (! hash_equals("{$verb} {$store->id}", trim($data['confirmation_phrase']))) {
            throw ValidationException::withMessages([
                'confirmation_phrase' => "Ketik persis {$verb} {$store->id} untuk melanjutkan.",
            ]);
        }
        if (! Hash::check($data['password'], (string) $request->user()->password)) {
            throw ValidationException::withMessages(['password' => 'Password Owner saat ini tidak sesuai.']);
        }

        $result = $rotate->handle(
            $store,
            $request->user(),
            $mode,
            $data['reason'],
            $data['backup_reference'],
            $data['password'],
            $data['confirmation_name'],
            $data['impact_hash'],
        );

        $request->session()->put('store_selection_required', true);
        $request->session()->forget(['selected_store_id', 'selected_store_user_id']);

        $success = match ($mode) {
            'report_reset' => 'Reset laporan selesai. Katalog, variasi, voucher, dan pengaturan outlet dipertahankan pada ID baru.',
            'hard_reset' => 'Hard reset selesai. Outlet baru memakai ID baru dan katalog lama sudah dihapus.',
            default => 'Outlet berhasil dihapus permanen. Akun Owner dan outlet lain tetap dipertahankan.',
        };
        if ($result->purge->status !== 'complete') {
            $success .= ' Pembersihan file outlet masih tertunda; catat Purge ID '.$result->purge->id.' untuk tindak lanjut Superadmin.';
        }

        return redirect()->route('stores.select')->with('success', $success);
    }

    private function currentStore(): Store
    {
        return StoreContext::get() ?? abort(403, 'Tidak ada outlet aktif.');
    }
}
