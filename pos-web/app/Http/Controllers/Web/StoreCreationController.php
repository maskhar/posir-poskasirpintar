<?php

namespace App\Http\Controllers\Web;

use App\Actions\Store\CreateStore;
use App\Http\Controllers\Controller;
use App\Models\BusinessProfile;
use App\Models\User;
use App\Support\StoreCreationAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class StoreCreationController extends Controller
{
    public function create(Request $request, StoreCreationAccess $access): Response|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->onboarding_status === 'completed' && ! $user->isSuperadmin(), 403);
        if (! $access->canCreate($user)) {
            return redirect()->route('stores.select')->with('error', $access->creationBlockedMessage($user));
        }

        $profile = BusinessProfile::query()->where('owner_id', $user->id)->first();

        return Inertia::render('Store/Create', [
            'businessProfile' => $profile ? ['name' => $profile->name, 'type' => $profile->type] : null,
        ]);
    }

    public function store(Request $request, CreateStore $create, StoreCreationAccess $access): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->onboarding_status === 'completed' && ! $user->isSuperadmin(), 403);
        if (! $access->canCreate($user)) {
            return redirect()->route('stores.select')->with('error', $access->creationBlockedMessage($user));
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'address' => ['required', 'string', 'max:1000'],
            'phone' => ['nullable', 'string', 'max:24'],
        ]);

        DB::transaction(function () use ($request, $create, $data, $access): void {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($user->onboarding_status === 'completed' && ! $user->isSuperadmin(), 403);
            abort_unless($access->canCreate($user), 403, $access->creationBlockedMessage($user));

            $store = $create->handle($user, $data['name']);
            $store->update(['address' => $data['address'], 'phone' => $data['phone'] ?? null]);
            // Keep the old outlet until its local outbox is fully reconciled.
            // The owner must explicitly choose the new shop.
        });

        $request->session()->put('store_selection_required', true);

        return redirect()->route('stores.select')->with('success', 'Toko dibuat. Pilih toko untuk melanjutkan.');
    }
}
