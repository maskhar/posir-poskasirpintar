<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Support\DisplayTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/** Tenant-explicit report and full data export for platform administrators. */
class AdminStoreDataController extends Controller
{
    /**
     * Report detail for a single route-bound store. Date range defaults to this month.
     * Every query includes store_id; this endpoint intentionally does not depend on StoreContext.
     */
    public function report(Request $request, Store $store): JsonResponse
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $from = $data['from'] ?? DisplayTime::now()->startOfMonth()->format('Y-m-d');
        $to = $data['to'] ?? DisplayTime::now()->endOfMonth()->format('Y-m-d');
        abort_if($from > $to, 422, 'Tanggal awal laporan harus sebelum atau sama dengan tanggal akhir.');

        $start = DisplayTime::startOfDayMs($from);
        $end = DisplayTime::endOfDayMs($to);
        $salesQuery = DB::table('sales')
            ->where('store_id', $store->id)
            ->whereNull('deleted_at')
            ->whereBetween('sold_at', [$start, $end]);

        $summary = [
            'sales_count' => (clone $salesQuery)->where('status', 'completed')->count(),
            'gross_sales' => (int) (clone $salesQuery)->where('status', 'completed')->sum('total'),
            'void_count' => (clone $salesQuery)->where('status', 'void')->count(),
            'void_amount' => (int) (clone $salesQuery)->where('status', 'void')->sum('total'),
            'open_count' => DB::table('sales')->where('store_id', $store->id)
                ->whereNull('deleted_at')->where('status', 'open')
                ->whereBetween('opened_at', [$start, $end])->count(),
            'refund_count' => Schema::hasTable('sale_refunds')
                ? DB::table('sale_refunds')->where('store_id', $store->id)
                    ->whereBetween('refunded_at', [$from.' 00:00:00', $to.' 23:59:59.999999'])->count()
                : 0,
            'refund_amount' => Schema::hasTable('sale_refunds')
                ? (int) DB::table('sale_refunds')->where('store_id', $store->id)
                    ->whereBetween('refunded_at', [$from.' 00:00:00', $to.' 23:59:59.999999'])->sum('amount')
                : 0,
            'cashflow_income' => (int) DB::table('cashflow_entries')->where('store_id', $store->id)
                ->whereNull('deleted_at')->where('direction', 'debit')->whereBetween('occurred_at', [$start, $end])->sum('amount'),
            'cashflow_expense' => (int) DB::table('cashflow_entries')->where('store_id', $store->id)
                ->whereNull('deleted_at')->where('direction', 'credit')->whereBetween('occurred_at', [$start, $end])->sum('amount'),
            'cashier_sessions' => (int) DB::table('cashier_sessions')->where('store_id', $store->id)
                ->whereNull('deleted_at')->whereBetween('opened_at', [$start, $end])->count(),
            'open_cashier_sessions' => (int) DB::table('cashier_sessions')->where('store_id', $store->id)
                ->whereNull('deleted_at')->whereBetween('opened_at', [$start, $end])->where('status', 'open')->count(),
        ];
        $summary['net_sales'] = $summary['gross_sales'] - $summary['refund_amount'];

        $paymentTotals = [];
        $daily = [];
        (clone $salesQuery)->where('status', 'completed')->select(['sold_at', 'total', 'payment_method', 'payment_allocations', 'change_due', 'discount', 'voucher_discount', 'tax', 'rounding_amount'])
            ->orderBy('sold_at')->cursor()->each(function ($sale) use (&$paymentTotals, &$daily): void {
                $day = DisplayTime::dayKey((int) $sale->sold_at);
                $daily[$day] ??= ['date' => $day, 'transactions' => 0, 'revenue' => 0];
                $daily[$day]['transactions']++;
                $daily[$day]['revenue'] += (int) $sale->total;

                $allocations = $sale->payment_allocations ? json_decode($sale->payment_allocations, true) : null;
                if (is_array($allocations)) {
                    foreach ($allocations as $allocation) {
                        $method = (string) ($allocation['method'] ?? 'other');
                        $amount = (int) ($allocation['amount'] ?? 0);
                        if ($method === 'cash') {
                            $amount = max(0, $amount - (int) ($sale->change_due ?? 0));
                        }
                        if ($amount > 0) {
                            $paymentTotals[$method] = ($paymentTotals[$method] ?? 0) + $amount;
                        }
                    }
                } else {
                    $method = (string) $sale->payment_method;
                    $paymentTotals[$method] = ($paymentTotals[$method] ?? 0) + (int) $sale->total;
                }
            });

        $sales = (clone $salesQuery)->orderByDesc('sold_at')->paginate(25, [
            'id', 'number', 'customer_name', 'status', 'payment_method', 'payment_allocations',
            'subtotal', 'discount_mode', 'discount_value', 'discount', 'voucher_code', 'voucher_discount', 'tax_type', 'tax_rate_bps', 'tax', 'rounding_amount', 'total', 'paid', 'change_due', 'sold_at', 'session_id', 'void_reason', 'voided_at',
        ])->withQueryString();

        return response()->json([
            'store' => ['id' => $store->id, 'name' => $store->name],
            'period' => ['from' => $from, 'to' => $to],
            'summary' => $summary,
            'payment_totals' => collect($paymentTotals)->map(fn ($amount, $method) => ['method' => $method, 'amount' => $amount])->values(),
            'daily' => collect($daily)->sortKeys()->values(),
            'sales' => $sales,
        ]);
    }

    /** Download a ZIP containing every store-scoped business table as CSV plus manifest. */
    public function exportAll(Store $store): BinaryFileResponse
    {
        $tables = [
            'categories', 'products', 'media', 'modifier_groups', 'modifier_options', 'product_modifier_groups',
            'cashier_sessions', 'sales', 'sale_items', 'cashflow_categories', 'cashflow_entries',
            'sale_voids', 'sale_void_approval_requests', 'sale_refunds', 'discount_vouchers',
            'cashier_sale_stock_movements', 'cashier_stock_conflicts', 'store_pos_settings', 'store_user',
            'sync_accepted_envelopes', 'legacy_sync_previews',
        ];

        $archivePath = tempnam(sys_get_temp_dir(), 'posir-store-export-');
        abort_unless($archivePath !== false, 500, 'File sementara ekspor tidak dapat dibuat.');

        $zip = new ZipArchive;
        abort_unless($zip->open($archivePath, ZipArchive::OVERWRITE) === true, 500, 'Arsip ekspor tidak dapat dibuat.');
        $manifest = [
            'product' => 'POSIR - POS Kasir Pintar',
            'exported_at' => DisplayTime::now()->toIso8601String(),
            'store' => $store->only(['id', 'owner_id', 'name', 'owner_name', 'address', 'phone', 'logo_path', 'logo_configured', 'archived_at', 'replacement_store_id', 'created_at', 'updated_at']),
            'format' => 'CSV per tabel dalam ZIP',
            'datasets' => [],
            'excluded' => ['sale_payment_evidence (foto bukti pembayaran bersifat sensitif; tidak disertakan)'],
            'images' => [],
            'notes' => ['legacy_sync_previews menyertakan snapshot sinkronisasi/pemulihan toko.', 'media.csv memuat metadata/base64 yang tersimpan di database; images/ berisi file objek yang ditemukan pada disk media terkonfigurasi. URL eksternal tidak diambil.'],
        ];

        $tempFiles = [];
        try {
            $this->addCsvToZip($zip, 'data/store_profile.csv', [
                array_keys($manifest['store']),
                array_values($manifest['store']),
            ], $tempFiles);

            $memberRows = [['user_id', 'name', 'email', 'phone', 'role', 'deactivated_at']];
            DB::table('store_user')->join('users', 'users.id', '=', 'store_user.user_id')
                ->where('store_user.store_id', $store->id)
                ->orderBy('store_user.id')
                ->select(['users.id as user_id', 'users.name', 'users.email', 'users.phone', 'store_user.role', 'users.deactivated_at'])
                ->chunk(200, function ($members) use (&$memberRows): void {
                    foreach ($members as $member) {
                        $memberRows[] = [(int) $member->user_id, $member->name, $member->email, $member->phone, $member->role, $member->deactivated_at];
                    }
                });
            $this->addCsvToZip($zip, 'data/store_members.csv', $memberRows, $tempFiles);

            foreach ($tables as $table) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'store_id')) {
                    continue;
                }

                $columns = Schema::getColumnListing($table);
                $tempCsv = tempnam(sys_get_temp_dir(), 'posir-csv-');
                abort_unless($tempCsv !== false, 500, 'File CSV sementara tidak dapat dibuat.');
                $handle = fopen($tempCsv, 'wb');
                if ($handle === false) {
                    @unlink($tempCsv);
                    abort(500, 'File CSV sementara tidak dapat dibuka.');
                }

                $rows = 0;
                try {
                    fputcsv($handle, $columns);
                    $query = DB::table($table)->where('store_id', $store->id);
                    foreach (in_array('id', $columns, true) ? ['id'] : $columns as $orderColumn) {
                        $query->orderBy($orderColumn);
                    }
                    $query->chunk(500, function ($chunk) use ($handle, $columns, &$rows): void {
                        foreach ($chunk as $record) {
                            $values = [];
                            foreach ($columns as $column) {
                                $value = $record->{$column};
                                if (is_string($value) && $this->looksLikeJson($value)) {
                                    $decoded = json_decode($value, true);
                                    if (json_last_error() === JSON_ERROR_NONE) {
                                        $value = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                    }
                                }
                                $values[] = is_string($value) && preg_match('/^[\x00-\x20]*[=+\-@]/', $value)
                                    ? "'".$value
                                    : $value;
                            }
                            fputcsv($handle, $values);
                            $rows++;
                        }
                    });
                } finally {
                    fclose($handle);
                }

                $zip->addFile($tempCsv, "data/{$table}.csv");
                // ZipArchive reads source file on close; retain temp paths until then.
                $manifest['datasets'][$table] = ['rows' => $rows, 'file' => "data/{$table}.csv"];
                $tempFiles[] = $tempCsv;
            }

            // Catalog images are resolved from tenant media hashes on the configured
            // storage disk. Never request or fetch remote_url values from the database.
            $mediaDisk = Storage::disk((string) config('sync.media_disk', 'public'));
            if (Schema::hasTable('media')) {
                DB::table('media')->where('store_id', $store->id)->whereNull('deleted_at')
                    ->whereNotNull('hash')->orderBy('id')->chunk(200, function ($mediaRows) use ($mediaDisk, $store, $zip, &$manifest): void {
                        foreach ($mediaRows as $media) {
                            if (! preg_match('/^[a-f0-9]{64}$/i', (string) $media->hash)) {
                                continue;
                            }
                            $extension = match ((string) $media->mime) {
                                'image/png' => 'png',
                                'image/webp' => 'webp',
                                'image/jpeg' => 'jpg',
                                default => null,
                            };
                            if ($extension === null) {
                                continue;
                            }

                            $path = "media/stores/{$store->id}/{$media->hash}.{$extension}";
                            if (! $mediaDisk->exists($path)) {
                                $manifest['images'][] = ['media_id' => $media->id, 'path' => $path, 'included' => false, 'reason' => 'file_not_found'];

                                continue;
                            }

                            $stream = $mediaDisk->readStream($path);
                            if (! is_resource($stream)) {
                                $manifest['images'][] = ['media_id' => $media->id, 'path' => $path, 'included' => false, 'reason' => 'file_unreadable'];

                                continue;
                            }
                            try {
                                $bytes = stream_get_contents($stream);
                            } finally {
                                fclose($stream);
                            }
                            if ($bytes === false) {
                                $manifest['images'][] = ['media_id' => $media->id, 'path' => $path, 'included' => false, 'reason' => 'file_unreadable'];

                                continue;
                            }

                            $archiveEntry = "images/{$store->id}/{$media->hash}.{$extension}";
                            $zip->addFromString($archiveEntry, $bytes);
                            $manifest['images'][] = ['media_id' => $media->id, 'path' => $path, 'archive' => $archiveEntry, 'included' => true];
                        }
                    });
            }

            $allSales = DB::table('sales')->where('store_id', $store->id)->whereNull('deleted_at');
            $grossSales = (int) (clone $allSales)->where('status', 'completed')->sum('total');
            $refundAmount = Schema::hasTable('sale_refunds')
                ? (int) DB::table('sale_refunds')->where('store_id', $store->id)->sum('amount')
                : 0;
            $reportRows = [
                ['indikator', 'nilai'],
                ['transaksi_selesai', (clone $allSales)->where('status', 'completed')->count()],
                ['omzet_kotor', $grossSales],
                ['transaksi_void', (clone $allSales)->where('status', 'void')->count()],
                ['nilai_void', (int) (clone $allSales)->where('status', 'void')->sum('total')],
                ['refund_count', Schema::hasTable('sale_refunds') ? DB::table('sale_refunds')->where('store_id', $store->id)->count() : 0],
                ['refund_amount', $refundAmount],
                ['omzet_bersih_setelah_refund', $grossSales - $refundAmount],
                ['arus_kas_masuk', (int) DB::table('cashflow_entries')->where('store_id', $store->id)->whereNull('deleted_at')->where('direction', 'debit')->sum('amount')],
                ['arus_kas_keluar', (int) DB::table('cashflow_entries')->where('store_id', $store->id)->whereNull('deleted_at')->where('direction', 'credit')->sum('amount')],
                ['sesi_kasir', (int) DB::table('cashier_sessions')->where('store_id', $store->id)->whereNull('deleted_at')->count()],
            ];
            $this->addCsvToZip($zip, 'reports/ringkasan.csv', $reportRows, $tempFiles);

            $dailyRows = [['tanggal_lokal', 'jumlah_transaksi', 'omzet']];
            $paymentRows = [['metode_pembayaran', 'jumlah']];
            $paymentTotals = [];
            $daily = [];
            (clone $allSales)->where('status', 'completed')->select(['sold_at', 'total', 'payment_method', 'payment_allocations', 'change_due'])
                ->orderBy('sold_at')->cursor()->each(function ($sale) use (&$daily, &$paymentTotals): void {
                    $day = $sale->sold_at === null ? 'tanpa_tanggal' : DisplayTime::dayKey((int) $sale->sold_at);
                    $daily[$day] ??= ['count' => 0, 'revenue' => 0];
                    $daily[$day]['count']++;
                    $daily[$day]['revenue'] += (int) $sale->total;

                    $allocations = $sale->payment_allocations ? json_decode($sale->payment_allocations, true) : null;
                    if (is_array($allocations)) {
                        foreach ($allocations as $allocation) {
                            $method = (string) ($allocation['method'] ?? 'other');
                            $amount = (int) ($allocation['amount'] ?? 0);
                            if ($method === 'cash') {
                                $amount = max(0, $amount - (int) ($sale->change_due ?? 0));
                            }
                            $paymentTotals[$method] = ($paymentTotals[$method] ?? 0) + $amount;
                        }
                    } else {
                        $method = (string) $sale->payment_method;
                        $paymentTotals[$method] = ($paymentTotals[$method] ?? 0) + (int) $sale->total;
                    }
                });

            ksort($daily);
            foreach ($daily as $day => $totals) {
                $dailyRows[] = [$day, $totals['count'], $totals['revenue']];
            }
            foreach ($paymentTotals as $method => $amount) {
                $paymentRows[] = [$method, $amount];
            }
            $this->addCsvToZip($zip, 'reports/penjualan-harian.csv', $dailyRows, $tempFiles);
            $this->addCsvToZip($zip, 'reports/metode-pembayaran.csv', $paymentRows, $tempFiles);
            $manifest['reports'] = [
                'ringkasan' => 'reports/ringkasan.csv',
                'penjualan_harian_rows' => count($dailyRows) - 1,
                'metode_pembayaran_rows' => count($paymentRows) - 1,
                'date_basis' => DisplayTime::zone(),
            ];

            $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $zip->close();
        } catch (\Throwable $error) {
            $zip->close();
            @unlink($archivePath);
            foreach ($tempFiles ?? [] as $tempFile) {
                @unlink($tempFile);
            }
            throw $error;
        }

        foreach ($tempFiles ?? [] as $tempFile) {
            @unlink($tempFile);
        }

        return response()->download($archivePath, 'posir-toko-'.$store->id.'-'.DisplayTime::now()->format('Ymd-His').'.zip')
            ->deleteFileAfterSend(true);
    }

    private function looksLikeJson(string $value): bool
    {
        return in_array(substr(ltrim($value), 0, 1), ['{', '['], true);
    }

    /** @param list<array<int, string|int|null>> $rows @param list<string> $tempFiles */
    private function addCsvToZip(ZipArchive $zip, string $archiveName, array $rows, array &$tempFiles): void
    {
        $tempCsv = tempnam(sys_get_temp_dir(), 'posir-report-');
        abort_unless($tempCsv !== false, 500, 'File laporan sementara tidak dapat dibuat.');
        $handle = fopen($tempCsv, 'wb');
        if ($handle === false) {
            @unlink($tempCsv);
            abort(500, 'File laporan sementara tidak dapat dibuka.');
        }
        try {
            foreach ($rows as $row) {
                fputcsv($handle, array_map(fn ($value) => is_string($value) && preg_match('/^[\x00-\x20]*[=+\-@]/', $value) ? "'".$value : $value, $row));
            }
        } finally {
            fclose($handle);
        }

        $zip->addFile($tempCsv, $archiveName);
        $tempFiles[] = $tempCsv;
    }
}
