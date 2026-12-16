<?php

namespace App\Http\Controllers\Web\Admin;

use App\Actions\ImportExport\BuildTemplate;
use App\Actions\ImportExport\CommitImport;
use App\Actions\ImportExport\PreviewImport;
use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Support\ImportExport\Dataset;
use App\Support\StoreContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Platform-only import into an explicitly route-bound store. Import actions
 * remain shared with the owner flow; this controller provides the tenant
 * context they require and binds each preview to its superadmin and store.
 */
class AdminStoreImportController extends Controller
{
    private const SESSION_PREFIX = 'admin_imports';

    public function template(Request $request, Store $store, Dataset $dataset, BuildTemplate $template): StreamedResponse
    {
        $this->authorizeTarget($request, $store);
        $this->ensureImportable($dataset);

        return $template->handle($dataset, 'csv');
    }

    public function preview(Request $request, Store $store, PreviewImport $preview): RedirectResponse
    {
        $this->authorizeTarget($request, $store);
        $validated = $request->validate([
            'dataset' => ['required', Rule::enum(Dataset::class)],
            'berkas' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:5120'],
        ], [
            'berkas.mimes' => 'Berkas harus berformat CSV atau XLSX.',
            'berkas.max' => 'Ukuran berkas maksimal 5 MB.',
        ], ['dataset' => 'jenis data', 'berkas' => 'berkas']);

        $dataset = Dataset::from($validated['dataset']);
        $this->ensureImportable($dataset);

        $result = $this->withStore($store, fn () => $preview->handle($dataset, $request->file('berkas')));
        Session::put(self::SESSION_PREFIX.'.'.$result['token'], [
            'actor_id' => (int) $request->user()->id,
            'store_id' => (int) $store->id,
            'dataset' => $dataset->value,
            'expires_at' => now()->addDay()->getTimestamp(),
        ]);

        return back()->with('admin_import_preview', $result);
    }

    public function commit(Request $request, Store $store, CommitImport $commit): RedirectResponse
    {
        $this->authorizeTarget($request, $store);
        $validated = $request->validate([
            'dataset' => ['required', Rule::enum(Dataset::class)],
            'token' => ['required', 'uuid'],
        ], [], ['dataset' => 'jenis data', 'token' => 'pratinjau']);

        $dataset = Dataset::from($validated['dataset']);
        $this->ensureImportable($dataset);
        $token = $validated['token'];
        $entry = Session::get(self::SESSION_PREFIX.'.'.$token);

        if (! is_array($entry)
            || ($entry['actor_id'] ?? null) !== (int) $request->user()->id
            || ($entry['store_id'] ?? null) !== (int) $store->id
            || ($entry['dataset'] ?? null) !== $dataset->value
            || ($entry['expires_at'] ?? 0) < now()->getTimestamp()) {
            throw ValidationException::withMessages([
                'token' => 'Pratinjau kedaluwarsa atau bukan milik toko ini. Unggah ulang berkasnya.',
            ]);
        }

        $result = DB::transaction(function () use ($store, $dataset, $token, $commit): array {
            // SQLite ignores FOR UPDATE; take a no-op write lock before
            // rechecking activity, so rotation cannot archive this ID mid-import.
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::table('stores')->where('id', $store->id)
                    ->update(['archived_at' => DB::raw('archived_at')]);
            }

            $lockedStore = Store::query()->whereKey($store->id)->lockForUpdate()->first();
            abort_unless($lockedStore !== null && $lockedStore->archived_at === null, 409,
                'Toko tidak aktif. Pratinjau impor tidak dapat diterapkan.');

            // CommitImport also uses a transaction; Laravel nests it in this
            // transaction so tenant lock spans every row written by importer.
            return $this->withStore($lockedStore, fn () => $commit->handle($dataset, $token));
        });
        Session::forget(self::SESSION_PREFIX.'.'.$token);

        $message = "{$result['applied']} baris diterapkan.";
        if ($result['skipped'] > 0) {
            $message .= " {$result['skipped']} baris dilewati karena error.";
        }

        return redirect()->route('admin.stores.show', $store)->with('success', $message);
    }

    private function authorizeTarget(Request $request, Store $store): void
    {
        abort_unless($request->user()?->isSuperadmin(), 403, 'Khusus superadmin.');
        abort_unless(DB::table('stores')->where('id', $store->id)->whereNull('archived_at')->exists(), 409,
            'Toko sudah diarsipkan atau diganti. Impor hanya tersedia untuk toko aktif.');
    }

    private function ensureImportable(Dataset $dataset): void
    {
        abort_if($dataset->importer() === null, 422, 'Jenis data ini tidak mendukung impor.');
    }

    private function withStore(Store $store, callable $callback): mixed
    {
        StoreContext::set($store);

        try {
            return $callback();
        } finally {
            // Platform routes have no store middleware. Never leak the target
            // tenant context into another operation/request in long-lived PHP.
            StoreContext::clear();
        }
    }
}
