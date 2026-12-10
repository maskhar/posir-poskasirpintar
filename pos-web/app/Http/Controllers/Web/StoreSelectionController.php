<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Support\StoreCreationAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class StoreSelectionController extends Controller
{
    public function index(Request $request, StoreCreationAccess $access): Response|RedirectResponse
    {
        $user = $request->user();
        if ($user->onboarding_status === 'pending') {
            return redirect()->route('onboarding.show');
        }

        $stores = $user->stores()->whereNull('stores.archived_at')->get();
        if ($stores->isEmpty()) {
            return $user->isSuperadmin()
                ? redirect()->route('admin.dashboard')
                : redirect()->route('stores.unavailable');
        }

        $ownedStores = $stores->filter(fn (Store $store) => $store->pivot->role === 'owner');
        if ($ownedStores->isEmpty()) {
            // A cashier belongs to one shop only; no arbitrary default when
            // pre-existing invalid memberships point at more than one shop.
            abort_unless($stores->count() === 1, 403,
                'Akun Kasir terhubung ke lebih dari satu toko. Hubungi pemilik toko.');
            $store = $stores->first();
            $user->forceFill(['current_store_id' => $store->id])->save();
            $request->session()->put('selected_store_user_id', (int) $user->id);
            $request->session()->put('selected_store_id', (int) $store->id);
            $request->session()->forget('store_selection_required');

            return redirect()->route('dashboard');
        }

        return Inertia::render('Store/Select', [
            'stores' => $stores->map(fn (Store $store) => [
                'id' => $store->id, 'name' => $store->name,
                'role' => $store->pivot->role,
            ])->values(),
            'currentStoreId' => $user->current_store_id,
            'canCreateStore' => $access->canCreate($user),
            'creationMessage' => $access->creationBlockedMessage($user),
        ]);
    }

    public function confirm(Request $request, Store $store): RedirectResponse
    {
        $user = $request->user();
        abort_if($user->onboarding_status === 'pending', 403);
        abort_if($store->archived_at !== null, 403, 'Toko arsip tidak dapat dipilih.');
        abort_unless($user->stores()->whereKey($store->id)
            ->whereNull('stores.archived_at')->exists(), 403, 'Bukan anggota toko ini.');

        $user->forceFill(['current_store_id' => $store->id])->save();
        $request->session()->put('selected_store_user_id', (int) $user->id);
        $request->session()->put('selected_store_id', (int) $store->id);
        $request->session()->forget('store_selection_required');

        return redirect()->route('dashboard');
    }
}
