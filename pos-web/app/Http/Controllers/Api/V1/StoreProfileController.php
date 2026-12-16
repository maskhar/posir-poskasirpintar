<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Prefix;
use Spatie\RouteAttributes\Attributes\Put;

#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'onboarding_complete', 'store'])]
class StoreProfileController extends Controller
{
    #[Get('stores/{store}/profile')]
    public function show(Request $request, Store $store): JsonResponse
    {
        $this->assertActiveMember($request, $store);

        return response()->json($this->payload($store));
    }

    #[Put('stores/{store}/profile')]
    public function update(Request $request, Store $store): JsonResponse
    {
        $this->assertActiveMember($request, $store);
        $membership = $request->user()->stores()->whereKey($store->id)->first();
        abort_unless($membership?->pivot->role === 'owner', 403, 'Hanya Owner outlet yang dapat mengubah profil toko.');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'owner_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'logo' => ['sometimes', 'nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'remove_logo' => ['sometimes', 'boolean'],
        ]);
        abort_if(($validated['remove_logo'] ?? false) && $request->hasFile('logo'), 422,
            'Hapus logo lama atau unggah logo baru dalam permintaan terpisah.');

        $diskName = (string) config('sync.media_disk', 'public');
        $disk = Storage::disk($diskName);
        $oldPath = $store->logo_path;
        $newPath = null;

        try {
            if ($request->hasFile('logo')) {
                $file = $request->file('logo');
                $newPath = $file->storeAs(
                    "media/stores/{$store->id}/profile",
                    Str::uuid().'.'.$file->guessExtension(),
                    $diskName,
                );
                if (! is_string($newPath) || $newPath === '') {
                    throw new \RuntimeException('Gagal menyimpan logo toko.');
                }
                $store->logo_path = $newPath;
                $store->logo_configured = true;
            } elseif ($validated['remove_logo'] ?? false) {
                $store->logo_path = null;
                $store->logo_configured = true;
            }

            $store->name = $validated['name'];
            if (array_key_exists('owner_name', $validated)) {
                $store->owner_name = $validated['owner_name'];
            }
            $store->save();
        } catch (\Throwable $exception) {
            if ($newPath) {
                $disk->delete($newPath);
            }
            throw $exception;
        }

        if ($oldPath && $oldPath !== $store->logo_path) {
            $disk->delete($oldPath);
        }

        return response()->json($this->payload($store->fresh()));
    }

    private function assertActiveMember(Request $request, Store $store): void
    {
        abort_if($store->archived_at !== null, 403, 'Toko arsip tidak dapat diubah.');
        abort_unless((int) StoreContext::id() === (int) $store->id, 403, 'Outlet aktif tidak cocok dengan profil yang diminta.');
        abort_unless($request->user()->stores()->whereKey($store->id)->exists(), 403, 'Bukan anggota toko ini.');
    }

    /** @return array{store_id:int,name:string,owner_name:?string,logo_url:?string,logo_configured:bool,attendance_latitude:?float,attendance_longitude:?float,attendance_radius_m:int} */
    private function payload(Store $store): array
    {
        $logoUrl = $store->logo_path
            ? Storage::disk((string) config('sync.media_disk', 'public'))->url($store->logo_path)
                .'?v='.($store->updated_at?->getTimestamp() ?? 0)
            : null;

        return [
            'store_id' => (int) $store->id,
            'name' => $store->name,
            'owner_name' => $store->owner_name ?: $store->owner?->name,
            'logo_url' => $logoUrl,
            'logo_configured' => (bool) $store->logo_configured,
            'attendance_latitude' => $store->attendance_latitude === null ? null : (float) $store->attendance_latitude,
            'attendance_longitude' => $store->attendance_longitude === null ? null : (float) $store->attendance_longitude,
            'attendance_radius_m' => (int) $store->attendance_radius_m,
        ];
    }
}
