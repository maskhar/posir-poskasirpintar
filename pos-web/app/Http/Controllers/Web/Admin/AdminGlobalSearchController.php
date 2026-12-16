<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AdminGlobalSearchController extends Controller
{
    /**
     * Search platform users and stores without exposing model serialization.
     * The route must remain inside the authenticated Superadmin route group.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $validator = Validator::make(['q' => $request->query('q')], [
            'q' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Kata pencarian tidak valid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $term = trim((string) $request->query('q'));

        if (mb_strlen($term) < 2) {
            return response()->json([
                'message' => 'Masukkan minimal 2 karakter.',
                'errors' => ['q' => ['Masukkan minimal 2 karakter.']],
            ], 422);
        }

        $pattern = '%'.$term.'%';

        $users = User::query()
            ->where(function ($query) use ($pattern) {
                $query->where('name', 'like', $pattern)
                    ->orWhere('email', 'like', $pattern);
            })
            ->with(['stores' => fn ($query) => $query
                ->select(['stores.id', 'stores.name'])
                ->withPivot('role')])
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'name', 'email', 'deactivated_at'])
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'active' => $user->deactivated_at === null,
                'stores' => $user->stores->map(fn (Store $store) => [
                    'id' => $store->id,
                    'name' => $store->name,
                    'role' => $store->pivot->role,
                ])->values(),
            ])->values();

        $stores = Store::query()
            ->where(function ($query) use ($pattern) {
                $query->where('name', 'like', $pattern)
                    ->orWhereHas('owner', fn ($owner) => $owner
                        ->where('name', 'like', $pattern)
                        ->orWhere('email', 'like', $pattern));
            })
            ->with('owner:id,name,email')
            ->withCount('users')
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'owner_id', 'name', 'archived_at'])
            ->map(fn (Store $store) => [
                'id' => $store->id,
                'name' => $store->name,
                'active' => $store->archived_at === null,
                'owner' => $store->owner ? [
                    'id' => $store->owner->id,
                    'name' => $store->owner->name,
                    'email' => $store->owner->email,
                ] : null,
                'member_count' => $store->users_count,
            ])->values();

        return response()->json([
            'query' => $term,
            'users' => $users,
            'stores' => $stores,
        ]);
    }
}
