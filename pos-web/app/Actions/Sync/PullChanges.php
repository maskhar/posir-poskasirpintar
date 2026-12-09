<?php

namespace App\Actions\Sync;

use App\Models\SyncModel;
use Illuminate\Support\Facades\Auth;

/**
 * Menarik perubahan satu entity untuk toko aktif: semua row updated_at > since
 * (termasuk tombstone), diurutkan updated_at ASC. Pull cashflow Kasir dibatasi
 * pada ledger penjualan + kategori sistem. cursor = updated_at terbesar yang
 * terlihat. Lihat kontrak: docs/api-contract.md §3.
 */
class PullChanges
{
    /**
     * @return array{entity:string,changes:list<array<string,mixed>>,cursor:int}
     */
    public function handle(string $entity, int $since): array
    {
        /** @var class-string<SyncModel> $modelClass */
        $modelClass = config("sync.entities.$entity");

        $canManageCashflow = Auth::user()?->can('cashflow.manage') ?? false;

        $rows = $modelClass::query()
            ->where('updated_at', '>', $since)
            // Kasir perlu ledger penjualan dan kategori bawaan untuk POS;
            // catatan kas manual/kategori lain tetap milik pemilik toko.
            ->when($entity === 'cashflow_entries' && ! $canManageCashflow,
                fn ($query) => $query->where('source', 'sale'))
            ->when($entity === 'cashflow_categories' && ! $canManageCashflow,
                fn ($query) => $query->where('is_system', 1))
            ->orderBy('updated_at')
            ->get();

        $changes = $rows->map(fn (SyncModel $row) => $this->toPayload($row, $entity))->all();
        $cursor = (int) ($rows->max('updated_at') ?? $since);

        return ['entity' => $entity, 'changes' => $changes, 'cursor' => $cursor];
    }

    /** Bentuk row server → payload yang cocok skema FE (SyncEntity). */
    private function toPayload(SyncModel $row, string $entity): array
    {
        $attrs = $row->attributesToArray();

        // Kolom server-only tidak dibocorkan ke client.
        unset($attrs['store_id'], $attrs['origin_device']);

        // Kolom lokal-FE dikembalikan default agar bentuk konsisten.
        $attrs['dirty'] = 0;
        $attrs['remote_id'] = null;

        // Media: byte tidak dikirim inline; FE muat dari remote_url.
        if ($entity === 'media') {
            $attrs['data'] = null;
        }

        return $attrs;
    }
}
