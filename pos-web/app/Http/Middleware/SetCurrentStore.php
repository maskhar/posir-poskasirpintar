<?php

namespace App\Http\Middleware;

use App\Models\Store;
use App\Support\StoreContext;
use Closure;
use Illuminate\Http\Request;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menetapkan toko aktif untuk request: dari header X-Store-Id (bila user anggota)
 * atau current_store_id user. Meng-set StoreContext (dipakai StoreScope) dan team
 * id spatie (dipakai cek permission per-toko). Wajib setelah auth:sanctum.
 */
class SetCurrentStore
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $requested = $request->header('X-Store-Id');

        if ($requested) {
            // Header API tidak memberi akses lintas tenant tanpa membership,
            // bahkan bagi superadmin. Ini mempertahankan kontrak sync lama.
            $store = $user?->stores()->whereKey($requested)->first();
        } else {
            $store = null;
            if ($user?->current_store_id !== null) {
                // Query ulang tiap request: relation currentStore yang tercache
                // dapat masih tampak aktif tepat setelah toko diarsipkan.
                $store = $user->isSuperadmin()
                    ? Store::query()->whereKey($user->current_store_id)->whereNull('archived_at')->first()
                    : $user->stores()->whereKey($user->current_store_id)->whereNull('stores.archived_at')->first();
            }

            $store ??= $user?->stores()->whereNull('stores.archived_at')->first();
        }

        // Tanpa toko aktif yang valid (mis. minta store yang bukan miliknya) →
        // tolak: endpoint sync selalu butuh konteks toko.
        abort_if($store === null, 403, 'Toko aktif tidak ditemukan.');
        abort_if($store->archived_at !== null, 403, 'Toko telah diarsipkan dan tidak menerima transaksi atau perubahan.');

        StoreContext::set($store);
        // Set eksplisit tiap request agar tidak ada kebocoran team id antar request.
        app(PermissionRegistrar::class)->setPermissionsTeamId($store->id);

        return $next($request);
    }

    public function terminate(): void
    {
        StoreContext::clear();
    }
}
