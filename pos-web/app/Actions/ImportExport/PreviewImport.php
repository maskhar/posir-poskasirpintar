<?php

namespace App\Actions\ImportExport;

use App\Support\ImportExport\Dataset;
use App\Support\StoreContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Langkah pertama impor: berkas dibaca dan dinilai, TAPI belum ditulis.
 *
 * Berkasnya disimpan sementara dan dikunci ke sesi pengunggahnya; langkah
 * kedua (CommitImport) membacanya lagi dari sana. Alternatifnya — menyimpan
 * ribuan baris hasil parse di session — akan meledak untuk berkas besar, dan
 * meminta user mengunggah ulang saat konfirmasi membuka celah berkasnya
 * berganti di antara dua langkah.
 */
class PreviewImport
{
    /** Baris yang dikirim ke layar; sisanya cukup diwakili ringkasan. */
    private const PREVIEW_LIMIT = 200;

    private const DISK = 'local';

    public function __construct(private readonly AnalyseImport $analyse) {}

    /** @return array<string,mixed> */
    public function handle(Dataset $dataset, UploadedFile $file): array
    {
        $storeId = StoreContext::id();
        abort_if($storeId === null, 403, 'Toko aktif tidak ditemukan.');
        $this->pruneStaleUploads($storeId);

        $token = (string) Str::uuid();
        $extension = mb_strtolower($file->getClientOriginalExtension() ?: 'csv');
        if (! in_array($extension, ['csv', 'txt', 'xlsx'], true)) {
            throw ValidationException::withMessages(['berkas' => 'Berkas harus berformat CSV atau XLSX.']);
        }
        $directory = "imports/stores/{$storeId}";
        $path = "{$directory}/{$token}.{$extension}";
        $disk = Storage::disk(self::DISK);
        $storedPath = null;

        try {
            // Short write lock: a reset cannot delete this folder before the
            // upload finishes. Parse after commit to avoid long POS write locks.
            DB::transaction(function () use ($storeId, $directory, $file, $token, $extension, $path, $disk, &$storedPath): void {
                $this->lockActiveStore($storeId);

                $storedPath = $disk->putFileAs($directory, $file, "{$token}.{$extension}");
                abort_unless($storedPath === $path, 503, 'Berkas pratinjau gagal disimpan. Coba lagi.');
            });

            $analysis = $this->analyse->handle($dataset, $disk->path($path), $extension);
            abort_unless(DB::table('stores')->where('id', $storeId)->whereNull('archived_at')->exists(), 409,
                'Toko tidak aktif. Unggah ulang setelah memilih toko aktif.');
        } catch (\Throwable $exception) {
            if ($storedPath === $path) {
                $disk->delete($path);
            }
            throw $exception;
        }

        // Token hanya berlaku untuk sesi yang mengunggahnya — tanpa ini, token
        // orang lain bisa ditebak dan datanya ikut tertulis ke toko penebak.
        Session::put("imports.{$token}", [
            'dataset' => $dataset->value,
            'path' => $path,
            'extension' => $extension,
            // A preview must not commit into a replacement store after reset.
            'store_id' => $storeId,
        ]);

        return [
            'token' => $token,
            'dataset' => $dataset->value,
            'filename' => $file->getClientOriginalName(),
            'summary' => $analysis['summary'],
            // Kolom `analysed` sengaja dibuang: layar cuma perlu status dan
            // alasannya, dan nilai mentahnya tidak perlu bolak-balik ke browser.
            'rows' => array_map(
                fn (array $row) => Arr::except($row, 'analysed'),
                array_slice($analysis['rows'], 0, self::PREVIEW_LIMIT),
            ),
            'truncated' => max(0, count($analysis['rows']) - self::PREVIEW_LIMIT),
        ];
    }

    /**
     * Pratinjau yang tidak pernah dikonfirmasi meninggalkan berkas. Dibersihkan
     * di sini (bukan lewat scheduler) supaya tidak ada job yang harus dijaga.
     */
    private function pruneStaleUploads(int $storeId): void
    {
        $disk = Storage::disk(self::DISK);
        $cutoff = now()->subDay()->getTimestamp();

        // Only this store owns the new folder. Old pre-migration uploads lack
        // tenant IDs; keep those until their existing 24-hour expiry applies.
        $ownedFolder = "imports/stores/{$storeId}";
        foreach (array_merge($disk->files($ownedFolder), $disk->files('imports')) as $file) {
            if (! preg_match('~^'.preg_quote($ownedFolder, '~').'/[0-9a-f-]{36}\.(csv|txt|xlsx)$~i', $file)
                && ! preg_match('~^imports/[0-9a-f-]{36}\.(csv|txt|xlsx)$~i', $file)) {
                continue;
            }
            if ($disk->lastModified($file) < $cutoff) {
                $disk->delete($file);
            }
        }
    }

    private function lockActiveStore(int $storeId): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            // SQLite ignores FOR UPDATE; a no-op UPDATE reserves the write lock.
            DB::table('stores')->where('id', $storeId)
                ->update(['archived_at' => DB::raw('archived_at')]);
        }

        $store = DB::table('stores')->where('id', $storeId)->lockForUpdate()->first();
        abort_unless($store !== null && $store->archived_at === null, 409,
            'Toko tidak aktif. Unggah ulang setelah memilih toko aktif.');
    }
}
