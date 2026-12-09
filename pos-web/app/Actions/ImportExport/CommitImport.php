<?php

namespace App\Actions\ImportExport;

use App\Support\ImportExport\Dataset;
use App\Support\StoreContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Langkah kedua impor: berkas yang tadi dipratinjau dibaca ulang dan baris
 * yang sah ditulis lewat WriteEntity (di dalam importer masing-masing),
 * sehingga hasil impor ikut ter-pull perangkat Android seperti perubahan lain.
 *
 * Baris error dilewati, bukan membatalkan seluruh berkas: 3 baris rusak dari
 * 500 tidak boleh menyandera 497 baris yang benar. Yang dilewati dilaporkan
 * jumlahnya.
 */
class CommitImport
{
    private const DISK = 'local';

    public function __construct(private readonly AnalyseImport $analyse) {}

    /** @return array{applied:int,skipped:int,summary:array<string,int>} */
    public function handle(Dataset $dataset, string $token): array
    {
        $storeId = StoreContext::id();
        abort_if($storeId === null, 403, 'Toko aktif tidak ditemukan.');
        $entry = Session::get("imports.{$token}");

        // Token terikat sesi pengunggah dan dataset-nya; kalau tidak cocok,
        // ini bukan berkas milik permintaan ini.
        if (! Str::isUuid($token)
            || ! is_array($entry)
            || ($entry['dataset'] ?? null) !== $dataset->value
            || ($entry['store_id'] ?? null) !== $storeId) {
            throw ValidationException::withMessages([
                'token' => 'Pratinjau sudah kedaluwarsa. Unggah ulang berkasnya.',
            ]);
        }

        $scoped = isset($entry['extension']);
        $extension = $scoped ? $entry['extension'] : pathinfo((string) ($entry['path'] ?? ''), PATHINFO_EXTENSION);
        $path = $scoped
            ? "imports/stores/{$storeId}/{$token}.{$extension}"
            : "imports/{$token}.{$extension}";
        if (! is_string($extension)
            || ! in_array($extension, ['csv', 'txt', 'xlsx'], true)
            || ! hash_equals($path, (string) ($entry['path'] ?? ''))) {
            throw ValidationException::withMessages([
                'token' => 'Pratinjau tidak valid. Unggah ulang berkasnya.',
            ]);
        }
        $disk = Storage::disk(self::DISK);

        if (! $disk->exists($path)) {
            throw ValidationException::withMessages([
                'token' => 'Berkas pratinjau sudah dibersihkan. Unggah ulang berkasnya.',
            ]);
        }

        $analysis = $this->analyse->handle($dataset, $disk->path($path), $extension);
        $importer = $analysis['importer'];

        $applied = 0;

        DB::transaction(function () use ($analysis, $importer, $storeId, &$applied) {
            // Even a zero-row preview must not claim success after reset.
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::table('stores')->where('id', $storeId)
                    ->update(['archived_at' => DB::raw('archived_at')]);
            }
            $store = DB::table('stores')->where('id', $storeId)->lockForUpdate()->first();
            abort_unless($store !== null && $store->archived_at === null, 409,
                'Toko tidak aktif. Unggah ulang setelah memilih toko aktif.');

            foreach ($analysis['rows'] as $row) {
                if ($row['status'] === 'error') {
                    continue;
                }

                $importer->apply($row['analysed']);
                $applied++;
            }
        });

        $disk->delete($path);
        Session::forget("imports.{$token}");

        return [
            'applied' => $applied,
            'skipped' => $analysis['summary']['error'],
            'summary' => $analysis['summary'],
        ];
    }
}
