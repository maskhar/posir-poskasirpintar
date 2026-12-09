<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Store\CreateStore;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreStoreRequest;
use App\Http\Requests\UpdateStoreRequest;
use App\Models\Store;
use App\Models\User;
use App\Support\StoreCreationAccess;
use App\Support\AuthResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Patch;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'onboarding_complete'])]
class StoreController extends Controller
{
    /**
     * Daftar toko milik/anggota user.
     */
    #[Get('stores')]
    public function index(Request $request): JsonResponse
    {
        return response()->json(['stores' => $this->listFor($request->user())]);
    }

    /**
     * Buat outlet baru — user otomatis jadi owner. Tidak mengubah toko aktif.
     */
    #[Post('stores')]
    public function store(StoreStoreRequest $request, CreateStore $action, StoreCreationAccess $access): JsonResponse
    {
        $user = $request->user();
        $store = DB::transaction(function () use ($user, $action, $access, $request): Store {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($access->canCreate($locked), 403, 'Akun ini tidak dapat membuat toko baru.');
            $recovering = $access->canRecover($locked);
            $store = $action->handle($locked, $request->validated('name'));
            // Detail outlet berlaku untuk setiap cabang, bukan hanya recovery.
            $store->update([
                'address' => $request->validated('address'),
                'phone' => $request->validated('phone'),
            ]);
            if ($recovering) {
                $locked->forceFill(['current_store_id' => $store->id])->save();
            }

            return $store;
        });

        return response()->json([
            'store' => ['id' => $store->id, 'name' => $store->name,
                'address' => $store->address, 'phone' => $store->phone, 'role' => 'owner'],
            'stores' => $this->listFor($user->fresh()),
        ], 201);
    }

    /** Pemilihan outlet eksplisit sesudah login, juga ketika cuma ada satu. */
    #[Post('stores/{store}/select')]
    public function select(Request $request, Store $store): JsonResponse
    {
        abort_if($store->archived_at !== null, 403, 'Toko arsip tidak dapat dipilih.');
        abort_unless($request->user()->stores()->whereKey($store->id)
            ->whereNull('stores.archived_at')->exists(), 403, 'Bukan anggota toko ini.');

        $request->user()->forceFill(['current_store_id' => $store->id])->save();

        return response()->json(AuthResponse::payload($request->user()->fresh()));
    }

    /**
     * Ubah informasi outlet. Hanya owner outlet tersebut yang boleh.
     */
    #[Patch('stores/{store}')]
    public function update(UpdateStoreRequest $request, Store $store): JsonResponse
    {
        abort_if($store->archived_at !== null, 403, 'Toko arsip tidak dapat diubah.');
        $membership = $request->user()->stores()->whereKey($store->getKey())->first();
        abort_if($membership === null, 403, 'Bukan anggota toko ini.');
        abort_unless($membership->pivot->role === 'owner', 403, 'Hanya pemilik yang bisa mengubah outlet.');

        $store->update($request->safe()->only(['name', 'address', 'phone']));

        return response()->json([
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'address' => $store->address,
                'phone' => $store->phone,
                'role' => $membership->pivot->role,
            ],
        ]);
    }

    /** @return Collection<int,array<string,mixed>> */
    private function listFor(User $user): Collection
    {
        return $user->stores()->whereNull('stores.archived_at')->get()->map(fn ($store) => [
            'id' => $store->id,
            'name' => $store->name,
            'address' => $store->address,
            'phone' => $store->phone,
            'role' => $store->pivot->role,
        ])->values();
    }
}
