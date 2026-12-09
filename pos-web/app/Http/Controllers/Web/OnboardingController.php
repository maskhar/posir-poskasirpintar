<?php

namespace App\Http\Controllers\Web;

use App\Actions\Onboarding\CompleteOnboarding;
use App\Actions\Onboarding\GetOnboardingState;
use App\Actions\Onboarding\SaveOnboardingDraft;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OnboardingController extends Controller
{
    public function show(Request $request, GetOnboardingState $state): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (($user->onboarding_status ?? 'completed') !== 'pending') {
            return $user->isSuperadmin()
                ? redirect()->route('admin.dashboard')
                : ($user->stores()->whereNull('stores.archived_at')->exists()
                    ? redirect()->route('stores.select')
                    : redirect()->route('stores.unavailable'));
        }

        return Inertia::render('Onboarding/Setup', [
            'onboarding' => $state->handle($user),
            'owner' => ['name' => $user->name, 'email' => $user->email],
        ]);
    }

    public function save(Request $request, SaveOnboardingDraft $save): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(($user->onboarding_status ?? 'completed') === 'pending', 403);

        $save->handle($user, $request->only([
            'owner_name',
            'owner_phone',
            'business_name',
            'business_type',
            'store_name',
            'store_address',
            'store_phone',
        ]));

        return back()->with('success', 'Progres tersimpan. Kamu bisa lanjut kapan saja.');
    }

    public function complete(Request $request, CompleteOnboarding $complete): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(($user->onboarding_status ?? 'completed') === 'pending', 403);

        $complete->handle($user);

        $request->session()->put('store_selection_required', true);

        return redirect()->route('stores.select')->with('success', 'Usaha berhasil disiapkan. Pilih toko untuk melanjutkan.');
    }
}
