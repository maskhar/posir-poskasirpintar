<?php

namespace App\Http\Controllers\Web;

use App\Actions\Store\CreateStore;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\StoreCreationAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class StoreUnavailableController extends Controller
{
    public function __invoke(Request $request, StoreCreationAccess $access): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->onboarding_status === 'pending') {
            return redirect()->route('onboarding.show');
        }

        if ($user->isSuperadmin()) {
            return redirect()->route('admin.dashboard');
        }

        if ($user->stores()->whereNull('stores.archived_at')->exists()) {
            return redirect()->route('stores.select');
        }

        return Inertia::render('Store/Unavailable', [
            'canCreateStore' => $access->canRecover($user),
            'creationMessage' => $access->creationBlockedMessage($user),
        ]);
    }

    public function create(Request $request, CreateStore $create, StoreCreationAccess $access): RedirectResponse
    {
        abort_unless($access->canRecover($request->user()), 403,
            $access->creationBlockedMessage($request->user()));

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($user, $access, $create, $validated): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($access->canRecover($locked), 403, 'Akun ini tidak dapat membuat toko baru.');

            $store = $create->handle($locked, $validated['name']);
            $store->update(['address' => $validated['address'] ?? null]);
            $locked->forceFill(['current_store_id' => $store->id])->save();
        });

        $request->session()->put('store_selection_required', true);

        return redirect()->route('stores.select')->with('success', 'Toko baru siap dipilih. Data toko sebelumnya tidak dipulihkan.');
    }
}
