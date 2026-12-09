<?php

namespace App\Http\Controllers\Web\Admin;

use App\Actions\Admin\ToggleSuperadmin;
use App\Actions\Store\CreateStore;
use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\User;
use App\Models\UserLifecyclePurge;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class AdminUserController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('q', ''));

        $users = User::query()
            ->with('stores:id,name')
            ->withCount('stores')
            ->withCount(['stores as owned_stores_count' => fn ($stores) => $stores->where('store_user.role', 'owner')->whereNull('stores.archived_at')])
            ->when($search !== '', fn ($query) => $query->where(
                fn ($sub) => $sub->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%"),
            ))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $users->getCollection()->transform(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'avatar_url' => $user->avatar_url,
            'stores_count' => $user->stores_count,
            'owned_stores_count' => $user->owned_stores_count,
            'stores' => $user->stores->map(fn (Store $store) => [
                'id' => $store->id,
                'name' => $store->name,
                'role' => $store->pivot->role,
            ])->all(),
            'is_superadmin' => $user->isSuperadmin(),
            'has_google' => filled($user->google_id),
            'created_at' => $user->created_at?->toIso8601String(),
        ]);

        $ownerIds = Store::query()->select('owner_id');
        $cashierMatches = DB::table('store_user')
            ->join('users as cashiers', 'cashiers.id', '=', 'store_user.user_id')
            ->where('store_user.role', 'cashier')
            ->where(fn ($query) => $query->where('cashiers.name', 'like', "%{$search}%")
                ->orWhere('cashiers.email', 'like', "%{$search}%"))
            ->select('store_user.store_id');

        $owners = User::query()
            ->whereIn('id', $ownerIds)
            ->when($search !== '', fn ($query) => $query->where(fn ($matching) => $matching
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhereIn('id', Store::query()->select('owner_id')->where('name', 'like', "%{$search}%"))
                ->orWhereIn('id', Store::query()->select('owner_id')->whereIn('id', $cashierMatches))))
            ->withCount(['stores as owned_stores_count' => fn ($query) => $query->where('store_user.role', 'owner')->whereNull('stores.archived_at')])
            ->latest()
            ->paginate(20, ['*'], 'owners_page')
            ->withQueryString();

        $groupStores = Store::query()->whereIn('owner_id', $owners->getCollection()->pluck('id'))
            ->with(['users' => fn ($query) => $query->wherePivot('role', 'cashier')])
            ->orderBy('name')->get()->groupBy('owner_id');

        $owners->getCollection()->transform(fn (User $owner) => [
            'owner' => $this->userSummary($owner),
            'stores' => ($groupStores->get($owner->id) ?? collect())->map(fn (Store $store) => [
                'id' => $store->id,
                'name' => $store->name,
                'archived_at' => $store->archived_at?->toIso8601String(),
                'cashiers' => $store->users->map(fn (User $cashier) => $this->userSummary($cashier))->values()->all(),
            ])->values()->all(),
        ]);

        // Akun tanpa kepemilikan atau membership kasir tidak punya induk di pohon.
        // Paginasikan terpisah supaya akun platform tetap bisa dijangkau meski jumlahnya besar.
        $otherUsers = User::query()
            ->whereNotIn('id', Store::query()->select('owner_id'))
            ->whereDoesntHave('stores', fn ($query) => $query->where('store_user.role', 'cashier'))
            ->when($search !== '', fn ($query) => $query->where(fn ($matching) => $matching
                ->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))
            ->latest()->paginate(20, ['*'], 'other_users_page')->withQueryString();
        $otherUsers->getCollection()->transform(fn (User $user) => $this->userSummary($user));

        return Inertia::render('Admin/Users/Index', [
            'users' => $users,
            'owners' => $owners,
            'other_users' => $otherUsers,
            'filters' => ['q' => $search],
            'destructive_actions_enabled' => (bool) config('store_lifecycle.destructive_enabled', false),
            'pending_user_purges' => UserLifecyclePurge::query()->where('status', 'pending')
                ->latest()->limit(20)->get(['id', 'users_deleted', 'stores_deleted', 'created_at'])
                ->map(fn (UserLifecyclePurge $purge) => [
                    'id' => $purge->id,
                    'users_deleted' => $purge->users_deleted,
                    'stores_deleted' => $purge->stores_deleted,
                    'created_at' => $purge->created_at?->toIso8601String(),
                ])->all(),
        ]);
    }

    private function userSummary(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'owned_stores_count' => $user->owned_stores_count ?? 0,
            'is_superadmin' => $user->isSuperadmin(),
            'is_active' => $user->isActive(),
        ];
    }

    public function store(Request $request, CreateStore $createStore): RedirectResponse
    {
        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => mb_strtolower(trim($email))]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required', 'email', 'max:255', 'unique:users,email',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (User::query()->whereRaw('LOWER(email) = ?', [$value])->exists()) {
                        $fail('Email sudah digunakan akun lain.');
                    }
                },
            ],
            'store_name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'confirmed', Password::min(12)],
        ]);

        DB::transaction(function () use ($data, $createStore): void {
            $owner = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'], // Cast User otomatis melakukan hashing.
            ]);

            $store = $createStore->handle($owner, $data['store_name']);
            $owner->forceFill(['current_store_id' => $store->id])->save();
        });

        return redirect()->route('admin.users.index')
            ->with('success', 'Akun Owner dan toko pertama berhasil dibuat. Berikan password awal lewat saluran privat.');
    }

    public function toggleSuperadmin(Request $request, User $user, ToggleSuperadmin $toggle): RedirectResponse
    {
        // Mencabut status dari diri sendiri akan mengunci pintu dari dalam:
        // halaman ini langsung tidak bisa dibuka lagi untuk mengembalikannya.
        if ($user->is($request->user())) {
            return back()->with('error', 'Status superadmin sendiri tidak bisa dicabut dari sini.');
        }

        $promoted = $toggle->handle($user);

        return back()->with(
            'success',
            $promoted
                ? "{$user->name} sekarang superadmin."
                : "Status superadmin {$user->name} dicabut.",
        );
    }
}
