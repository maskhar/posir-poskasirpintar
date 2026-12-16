<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Web\StoreSettingsRequest;
use App\Models\Store;
use App\Support\StoreContext;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class StoreSettingsController extends Controller
{
    public function edit(): Response
    {
        $store = $this->currentStore();
        // Pengaturan toko menampilkan roster anggota dan data konfigurasi;
        // halaman ini khusus Owner, bukan layar operasional Kasir.
        $this->authorize('update', $store);

        return Inertia::render('Store/Edit', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'address' => $store->address,
                'phone' => $store->phone,
                'attendance_latitude' => $store->attendance_latitude,
                'attendance_longitude' => $store->attendance_longitude,
                'attendance_radius_m' => $store->attendance_radius_m,
                'owner_id' => $store->owner_id,
                'created_at' => $store->created_at,
            ],
            'members' => $store->users()->get()->map(fn ($user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar_url' => $user->avatar_path
                    ? route('store.members.photo', $user->id)
                    : $user->avatar_url,
                'role' => $user->pivot->role,
                'is_owner' => $user->id === $store->owner_id,
                'can_edit' => in_array($user->pivot->role, ['cashier', 'employee'], true)
                    && $user->isActive()
                    && ! $user->isSuperadmin()
                    && ! $user->stores()->where('stores.id', '!=', $store->id)
                        ->whereNull('stores.archived_at')->exists(),
            ]),
            'can_update' => request()->user()->can('update', $store),
            'destructive_actions_enabled' => (bool) config('store_lifecycle.destructive_enabled'),
            'can_delete_outlet' => request()->user()->stores()
                ->wherePivot('role', 'owner')->whereNull('stores.archived_at')->count() > 1,
        ]);
    }

    public function update(StoreSettingsRequest $request): RedirectResponse
    {
        $store = $this->currentStore();
        $this->authorize('update', $store);

        $store->forceFill($request->safe()->only([
            'name', 'address', 'phone', 'attendance_latitude', 'attendance_longitude', 'attendance_radius_m',
        ]))->save();

        return back()->with('success', 'Pengaturan toko disimpan.');
    }

    /** Toko aktif dijamin ada oleh middleware 'store' (SetCurrentStore). */
    private function currentStore(): Store
    {
        return StoreContext::get() ?? abort(403, 'Tidak ada toko aktif.');
    }
}
