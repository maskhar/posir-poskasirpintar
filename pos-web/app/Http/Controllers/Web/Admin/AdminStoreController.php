<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\CashflowEntry;
use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Scopes\StoreScope;
use App\Models\Store;
use App\Models\SyncModel;
use App\Models\User;
use App\Support\DisplayTime;
use App\Support\MediaRef;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Daftar toko lintas tenant. Semua query entity sync di sini melepas StoreScope
 * secara eksplisit — lihat alasannya di PlatformOverview.
 */
class AdminStoreController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('q', ''));

        $stores = Store::query()
            ->with('owner:id,name,email')
            ->withCount('users')
            ->when($search !== '', fn ($query) => $query->where('name', 'like', "%{$search}%"))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        // Agregat dihitung sekali untuk halaman ini, bukan per baris.
        $ids = $stores->pluck('id');
        $products = $this->countBy(Product::class, $ids);
        $sales = Sale::withoutGlobalScope(StoreScope::class)
            ->whereNull('deleted_at')
            ->where('status', 'completed')
            ->whereIn('store_id', $ids)
            ->groupBy('store_id')
            ->selectRaw('store_id, count(*) as orders, coalesce(sum(total), 0) as revenue')
            ->get()
            ->keyBy('store_id');

        $stores->getCollection()->transform(fn (Store $store) => [
            'id' => $store->id,
            'name' => $store->name,
            'owner' => $store->owner?->only(['id', 'name', 'email']),
            'members' => $store->users_count,
            'products' => (int) ($products[$store->id] ?? 0),
            'orders' => (int) ($sales[$store->id]->orders ?? 0),
            'revenue' => (int) ($sales[$store->id]->revenue ?? 0),
            'created_at' => $store->created_at?->toIso8601String(),
            'archived_at' => $store->archived_at?->toIso8601String(),
            'replacement_store_id' => $store->replacement_store_id,
        ]);

        return Inertia::render('Admin/Stores/Index', [
            'stores' => $stores,
            'filters' => ['q' => $search],
            'pending_purges' => Schema::hasTable('store_lifecycle_purges')
                ? DB::table('store_lifecycle_purges')->where('status', 'pending')
                    ->orderBy('created_at')->limit(20)
                    ->get(['id', 'store_id', 'action', 'created_at'])
                    ->map(fn ($purge) => [
                        'id' => $purge->id,
                        'store_id' => (int) $purge->store_id,
                        'action' => $purge->action,
                        'created_at' => $purge->created_at,
                    ])->all()
                : [],
        ]);
    }

    public function show(Request $request, Store $store): Response
    {
        $products = Product::withoutGlobalScope(StoreScope::class)
            ->where('store_id', $store->id)->whereNull('deleted_at')
            ->orderBy('name')->paginate(25, ['id', 'name', 'sku', 'barcode', 'price', 'stock', 'track_stock', 'active', 'image_path'], 'products_page');
        $imageUrls = Media::withoutGlobalScope(StoreScope::class)
            ->where('store_id', $store->id)
            ->whereIn('id', $products->getCollection()->pluck('image_path')->map(fn ($ref) => MediaRef::id($ref))->filter())
            ->whereNull('deleted_at')->pluck('remote_url', 'id');
        $products->getCollection()->transform(fn (Product $product) => [
            'id' => $product->id, 'name' => $product->name, 'sku' => $product->sku,
            'barcode' => $product->barcode, 'price' => (int) $product->price,
            'stock' => (int) $product->stock, 'track_stock' => (bool) $product->track_stock,
            'active' => (bool) $product->active, 'image_path' => $product->image_path,
            'image_url' => $imageUrls[MediaRef::id($product->image_path)] ?? null,
        ]);
        $media = Media::withoutGlobalScope(StoreScope::class)
            ->where('store_id', $store->id)->whereNull('deleted_at')
            ->orderByDesc('updated_at')->paginate(25, ['id', 'mime', 'width', 'height', 'bytes', 'remote_url', 'updated_at'], 'media_page');
        $categories = Category::withoutGlobalScope(StoreScope::class)
            ->where('store_id', $store->id)->whereNull('deleted_at')
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name', 'sort_order', 'color']);
        $sales = Sale::withoutGlobalScope(StoreScope::class)
            ->whereNull('deleted_at')
            ->where('store_id', $store->id);

        $salesPage = (clone $sales)
            ->orderByDesc('sold_at')
            ->paginate(25, ['id', 'number', 'total', 'status', 'payment_method', 'sold_at'], 'sales_page')
            ->withQueryString();
        $salesPage->getCollection()->transform(fn (Sale $sale) => [
                'id' => $sale->id,
                'number' => $sale->number,
                'total' => (int) $sale->total,
                'status' => $sale->status,
                'payment_method' => $sale->payment_method,
                'sold_at' => (int) $sale->sold_at,
            ]);
        $members = $store->users()->get()->map(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->pivot->role,
            'is_superadmin' => $user->isSuperadmin(),
            'is_active' => $user->isActive(),
        ])->all();
        $eligibleOwners = User::query()
            ->whereNull('deactivated_at')
            ->whereHas('stores', fn ($query) => $query
                ->where('store_user.role', 'owner')
                ->whereNull('stores.archived_at'))
            ->where('users.id', '!=', $store->owner_id)
            ->orderBy('name')->get(['id', 'name', 'email'])
            ->map(fn (User $user) => $user->only(['id', 'name', 'email']))->all();

        return Inertia::render('Admin/Stores/Show', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'owner' => $store->owner?->only(['id', 'name', 'email']),
                'created_at' => $store->created_at?->toIso8601String(),
                'archived_at' => $store->archived_at?->toIso8601String(),
                'replacement_store_id' => $store->replacement_store_id,
            ],
            'kpi' => [
                'products' => Product::withoutGlobalScope(StoreScope::class)
                    ->whereNull('deleted_at')->where('store_id', $store->id)->count(),
                'orders' => (clone $sales)->where('status', 'completed')->count(),
                'revenue' => (int) (clone $sales)->where('status', 'completed')->sum('total'),
                'cashflow_entries' => CashflowEntry::withoutGlobalScope(StoreScope::class)
                    ->whereNull('deleted_at')->where('store_id', $store->id)->count(),
                'media' => Media::withoutGlobalScope(StoreScope::class)->where('store_id', $store->id)->whereNull('deleted_at')->count(),
                'members' => count($members),
            ],
            'last_activity' => $this->lastActivity($store),
            'members' => $members,
            'eligible_owners' => $eligibleOwners,
            'recent_sales' => $salesPage->items(),
            'sales' => $salesPage,
            'products' => $products,
            'categories' => $categories,
            'media' => $media,
            'destructive_actions_enabled' => (bool) config('store_lifecycle.destructive_enabled', false),
            'admin_import_preview' => $request->session()->get('admin_import_preview'),
        ]);
    }

    public function archive(Request $request, Store $store): RedirectResponse
    {
        $request->validate(['confirmation' => ['required', 'in:ARSIPKAN']]);
        DB::transaction(function () use ($store): void {
            $locked = Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            if ($locked->archived_at !== null) {
                return;
            }
            $locked->forceFill(['archived_at' => now()])->save();
            // Jangan ganti ID toko atau hapus pivot: arsip tetap bisa diaudit.
        });

        return redirect()->route('admin.stores.show', $store)->with('success', 'Toko diarsipkan. Transaksi dan sinkronisasi toko ini dihentikan; data lama tetap tersedia untuk audit.');
    }

    public function fresh(Request $request, Store $store): RedirectResponse
    {
        abort_unless($store->archived_at !== null, 422, 'Arsipkan toko lama sebelum membuat toko kosong pengganti.');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'member_ids' => ['sometimes', 'array'],
            'member_ids.*' => ['integer', 'distinct', Rule::exists('store_user', 'user_id')->where('store_id', $store->id)->where('role', 'cashier')],
        ]);
        $newStore = DB::transaction(function () use ($store, $data): Store {
            $locked = Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->archived_at !== null, 422, 'Toko belum diarsipkan.');
            if ($locked->replacement_store_id !== null) {
                return Store::query()->findOrFail($locked->replacement_store_id);
            }
            $owner = $locked->owner;
            abort_unless($owner !== null && $owner->isActive(), 422, 'Owner aktif diperlukan untuk toko baru.');
            $new = app(\App\Actions\Store\CreateStore::class)->handle($owner, $data['name']);
            foreach ($data['member_ids'] ?? [] as $memberId) {
                if ((int) $memberId === (int) $owner->id) {
                    continue;
                }
                $role = $store->users()->whereKey($memberId)->firstOrFail()->pivot->role;
                $member = User::query()->findOrFail($memberId);
                abort_unless($member->isActive(), 422, 'Anggota nonaktif tidak dapat dipindahkan ke toko baru.');
                $new->users()->attach($memberId, ['role' => $role]);
                app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($new->id);
                $member->assignRole($role);
            }
            // Store id lama tetap terikat di catatan audit, toko baru tidak menyalin transaksi/stok/media.
            $owner->forceFill(['current_store_id' => $new->id])->save();
            $locked->forceFill(['replacement_store_id' => $new->id])->save();

            return $new;
        });

        return redirect()->route('admin.stores.show', $newStore)->with('success', 'Toko kosong dibuat. Data lama tetap berada di toko arsip.');
    }

    public function transferOwner(Request $request, Store $store): RedirectResponse
    {
        abort_if($store->archived_at !== null, 422, 'Kepemilikan toko arsip tidak dapat dialihkan.');
        $data = $request->validate(['owner_user_id' => ['required', 'integer', 'exists:users,id']]);
        $newOwner = User::query()->findOrFail($data['owner_user_id']);
        abort_unless($newOwner->isActive(), 422, 'Pemilik baru harus memiliki akun aktif.');
        abort_unless($newOwner->stores()->wherePivot('role', 'owner')->whereNull('stores.archived_at')->exists(), 422, 'Pemilik baru harus memiliki akun Owner aktif.');
        abort_if((int) $newOwner->id === (int) $store->owner_id, 422, 'Akun tersebut sudah menjadi pemilik toko.');

        DB::transaction(function () use ($store, $newOwner): void {
            $locked = Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->archived_at !== null, 422, 'Kepemilikan toko arsip tidak dapat dialihkan.');
            $oldOwner = User::query()->findOrFail($locked->owner_id);
            $pivot = DB::table('store_user')->where('store_id', $locked->id)->where('user_id', $newOwner->id)->first();
            $registrar = app(\Spatie\Permission\PermissionRegistrar::class);
            $registrar->setPermissionsTeamId($locked->id);
            $oldOwner->removeRole('owner');
            if ($oldOwner->current_store_id === $locked->id) {
                $fallback = $oldOwner->stores()->where('stores.id', '!=', $locked->id)->whereNull('stores.archived_at')->first();
                $oldOwner->forceFill(['current_store_id' => $fallback?->id])->save();
            }
            $locked->users()->detach($oldOwner->id);

            if (! $pivot) {
                $locked->users()->attach($newOwner->id, ['role' => 'owner']);
            } else {
                $locked->users()->updateExistingPivot($newOwner->id, ['role' => 'owner']);
            }
            $registrar->setPermissionsTeamId($locked->id);
            if ($newOwner->hasRole('cashier')) {
                $newOwner->removeRole('cashier');
            }
            if (! $newOwner->hasRole('owner')) {
                $newOwner->assignRole('owner');
            }
            $locked->forceFill(['owner_id' => $newOwner->id])->save();
            if ($newOwner->current_store_id === null || $newOwner->current_store_id === $locked->id) {
                $newOwner->forceFill(['current_store_id' => $locked->id])->save();
            }
        });

        return redirect()->route('admin.stores.show', $store)->with('success', 'Pemilik toko berhasil dialihkan. Riwayat transaksi dan data toko tetap utuh.');
    }

    public function revokeMember(Request $request, Store $store, User $user): RedirectResponse
    {
        DB::transaction(function () use ($store, $user): void {
            $locked = Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->archived_at !== null, 422, 'Akses toko arsip tidak dapat diubah.');
            abort_if((int) $locked->owner_id === (int) $user->id, 422, 'Pemilik toko harus dialihkan dahulu.');
            $membership = $locked->users()->whereKey($user->id)->firstOrFail();
            abort_unless($membership->pivot->role === 'cashier', 422, 'Hanya akses Kasir yang dapat dicabut.');
            app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($locked->id);
            $user->removeRole('cashier');
            $locked->users()->detach($user->id);
            if ($user->current_store_id === $locked->id) {
                $fallback = $user->stores()->whereNull('stores.archived_at')->first();
                $user->forceFill(['current_store_id' => $fallback?->id])->save();
            }
        });

        return back()->with('success', 'Akses Kasir dicabut dari toko ini. Akses toko lain tidak berubah.');
    }

    /**
     * Kapan terakhir toko ini "hidup". Dibaca dari updated_at (epoch ms) row
     * terbaru — sinyal yang sama dengan yang dipakai sinkronisasi.
     */
    private function lastActivity(Store $store): ?string
    {
        $latest = Sale::withoutGlobalScope(StoreScope::class)
            ->where('store_id', $store->id)
            ->max('updated_at');

        return $latest ? DisplayTime::toLocal((int) $latest)->toIso8601String() : null;
    }

    /**
     * @param  class-string<SyncModel>  $model
     * @param  Collection<int,int>  $storeIds
     * @return Collection<int,int>
     */
    private function countBy(string $model, Collection $storeIds): Collection
    {
        return $model::withoutGlobalScope(StoreScope::class)
            ->whereNull('deleted_at')
            ->whereIn('store_id', $storeIds)
            ->groupBy('store_id')
            ->selectRaw('store_id, count(*) as total')
            ->pluck('total', 'store_id');
    }
}
