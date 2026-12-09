<?php

namespace App\Actions\Sync;

use App\Sync\RejectReason;
use App\Sync\SyncRejection;
use Illuminate\Support\Facades\Storage;

/**
 * Menyimpan byte media (base64) ke disk penyimpanan dan mengembalikan URL publik.
 * Ini seam ke object storage: ganti disk di config/sync.php tanpa ubah pemanggil.
 */
class StoreMediaPayload
{
    /**
     * @return string remote_url hasil simpan
     */
    public function handle(string $id, string $base64, string $mime): string
    {
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id)) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        $binary = base64_decode($base64, true);
        if ($binary === false || $binary === '' || strlen($binary) > (int) config('sync.media_max_binary_bytes', 6 * 1024 * 1024)) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        $imageInfo = @getimagesizefromstring($binary);
        $detectedMime = $imageInfo['mime'] ?? null;
        if (! $imageInfo || $detectedMime !== $mime || ($imageInfo[0] ?? 0) <= 0 || ($imageInfo[1] ?? 0) <= 0) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        $disk = config('sync.media_disk', 'public');
        $ext = match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/jpeg' => 'jpg',
        };
        $hash = hash('sha256', $binary);
        $storeId = \App\Support\StoreContext::id();
        if ($storeId === null) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }
        $path = "media/stores/{$storeId}/{$hash}.{$ext}";

        if (! Storage::disk($disk)->exists($path) && ! Storage::disk($disk)->put($path, $binary)) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        return Storage::disk($disk)->url($path);
    }
}
