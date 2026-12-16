<?php

use App\Http\Controllers\Web\CashflowCategoryController;
use App\Http\Controllers\Web\CashflowController;
use App\Http\Controllers\Web\AttendanceReportController;
use App\Http\Controllers\Web\CashierSessionController;
use App\Http\Controllers\Web\CashierStockConflictController;
use App\Http\Controllers\Web\CategoryController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\ImportExportController;
use App\Http\Controllers\Web\PaymentEvidenceController;
use App\Http\Controllers\Web\PosController;
use App\Http\Controllers\Web\PosCheckoutSettingsController;
use App\Http\Controllers\Web\ProductController;
use App\Http\Controllers\Web\ProductModifierController;
use App\Http\Controllers\Web\ReportController;
use App\Http\Controllers\Web\SaleController;
use App\Http\Controllers\Web\SaleRefundController;
use App\Http\Controllers\Web\StoreMemberController;
use App\Http\Controllers\Web\StoreLifecycleController;
use App\Http\Controllers\Web\StoreCreationController;
use App\Http\Controllers\Web\StoreSelectionController;
use App\Http\Controllers\Web\StoreSettingsController;
use App\Http\Controllers\Web\StoreReceiptSettingsController;
use App\Http\Controllers\Web\StoreSwitchController;
use App\Http\Controllers\Web\StoreUnavailableController;
use App\Http\Controllers\Web\Auth\ChangePasswordController;
use App\Http\Controllers\Web\OnboardingController;
use App\Http\Middleware\EnsureOnboardingComplete;
use App\Http\Middleware\EnsureStoreSelected;
use Illuminate\Support\Facades\Route;

// Pengaturan akun tersedia meski superadmin tidak punya toko aktif.
Route::middleware('auth')->group(function () {
    Route::get('mulai', [OnboardingController::class, 'show'])->name('onboarding.show');
    Route::put('mulai', [OnboardingController::class, 'save'])->name('onboarding.save');
    Route::post('mulai/selesai', [OnboardingController::class, 'complete'])
        ->middleware('throttle:10,1')->name('onboarding.complete');
    Route::get('akun/password', [ChangePasswordController::class, 'edit'])->name('account.password.edit');
    Route::put('akun/password', [ChangePasswordController::class, 'update'])->name('account.password.update');
    Route::get('toko/tidak-aktif', StoreUnavailableController::class)->name('stores.unavailable');
    Route::post('toko/tidak-aktif/buat', [StoreUnavailableController::class, 'create'])
        ->middleware('throttle:5,1')->name('stores.recover');
    Route::get('toko/pilih', [StoreSelectionController::class, 'index'])->name('stores.select');
    Route::post('toko/pilih/{store}', [StoreSelectionController::class, 'confirm'])->name('stores.select.confirm');
    Route::get('toko/baru', [StoreCreationController::class, 'create'])->name('stores.create');
    Route::post('toko/baru', [StoreCreationController::class, 'store'])
        ->middleware('throttle:5,1')->name('stores.store');
});

/*
 * Semua halaman milik pemilik toko. Middleware 'store' (SetCurrentStore) WAJIB
 * ada di sini: StoreScope fail-open — tanpa toko aktif query tidak dibatasi
 * sama sekali, jadi konteks toko harus dipastikan sebelum halaman apa pun
 * menyentuh entity sync.
 */
Route::middleware(['auth', EnsureOnboardingComplete::class, EnsureStoreSelected::class, 'store'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    Route::prefix('kasir')->name('pos.')->group(function () {
        Route::get('/', [PosController::class, 'index'])->name('index');
        Route::post('sesi/buka', [PosController::class, 'openSession'])->name('sessions.open');
        Route::post('checkout', [PosController::class, 'checkout'])->middleware('throttle:60,1')->name('checkout');
        Route::post('sesi/tutup', [PosController::class, 'closeSession'])->name('sessions.close');
    });


    Route::post('toko/aktif/{store}', StoreSwitchController::class)->name('stores.switch');

    // Katalog
    Route::prefix('produk')->name('products.')->group(function () {
        Route::get('/', [ProductController::class, 'index'])->name('index');
        Route::get('baru', [ProductController::class, 'create'])->name('create');
        Route::post('/', [ProductController::class, 'store'])->name('store');
        Route::get('{product}/ubah', [ProductController::class, 'edit'])->name('edit');
        Route::put('{product}', [ProductController::class, 'update'])->name('update');
        Route::delete('{product}', [ProductController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('produk/opsi')->name('modifier-groups.')->group(function () {
        Route::get('/', [ProductModifierController::class, 'index'])->name('index');
        Route::post('/', [ProductModifierController::class, 'store'])->name('store');
        Route::post('{modifierGroup}/ubah', [ProductModifierController::class, 'update'])->name('update');
        Route::delete('{modifierGroup}', [ProductModifierController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('kategori')->name('categories.')->group(function () {
        Route::get('/', [CategoryController::class, 'index'])->name('index');
        Route::post('/', [CategoryController::class, 'store'])->name('store');
        Route::put('{category}', [CategoryController::class, 'update'])->name('update');
        Route::delete('{category}', [CategoryController::class, 'destroy'])->name('destroy');
    });

    // Transaksi
    Route::prefix('transaksi')->name('sales.')->group(function () {
        Route::get('/', [SaleController::class, 'index'])->name('index');
        Route::get('{sale}', [SaleController::class, 'show'])->name('show');
        Route::post('{sale}/batal', [SaleController::class, 'void'])->name('void');
        Route::post('{sale}/refund', [SaleRefundController::class, 'store'])
            ->middleware('throttle:5,1')->name('refund');
    });

    // Foto bukti pembayaran disimpan privat; hanya Owner toko aktif dapat
    // melihatnya dan mencatat hasil pemeriksaan aplikasi merchant.
    Route::prefix('bukti-pembayaran')->name('payment-evidence.')->group(function () {
        Route::get('/', [PaymentEvidenceController::class, 'index'])->name('index');
        Route::get('{evidenceId}/foto', [PaymentEvidenceController::class, 'photo'])->name('photo');
        Route::post('{evidenceId}/periksa', [PaymentEvidenceController::class, 'review'])->name('review');
    });

    // Arus kas
    Route::prefix('kas')->name('cashflow.')->group(function () {
        Route::get('/', [CashflowController::class, 'index'])->name('index');
        Route::post('/', [CashflowController::class, 'store'])->name('store');
        Route::put('{entry}', [CashflowController::class, 'update'])->name('update');
        Route::delete('{entry}', [CashflowController::class, 'destroy'])->name('destroy');

        Route::post('kategori', [CashflowCategoryController::class, 'store'])->name('categories.store');
        Route::put('kategori/{category}', [CashflowCategoryController::class, 'update'])->name('categories.update');
        Route::delete('kategori/{category}', [CashflowCategoryController::class, 'destroy'])->name('categories.destroy');
    });

    Route::get('sesi-kasir', [CashierSessionController::class, 'index'])->name('sessions.index');
    Route::get('sesi-kasir/{session}', [CashierSessionController::class, 'show'])->name('sessions.show');
    Route::get('sesi-kasir/{session}/laporan.pdf', [CashierSessionController::class, 'downloadPdf'])->name('sessions.pdf');

    Route::prefix('rekonsiliasi-stok')->name('stock-conflicts.')->group(function () {
        Route::get('/', [CashierStockConflictController::class, 'index'])->name('index');
        Route::post('{conflict}/selesaikan', [CashierStockConflictController::class, 'resolve'])->name('resolve');
    });

    // Laporan & chart
    Route::get('laporan', [ReportController::class, 'index'])->name('reports.index');
    Route::get('laporan/cetak', [ReportController::class, 'print'])->name('reports.print');
    Route::get('laporan/absensi', [AttendanceReportController::class, 'index'])->name('reports.attendance');
    Route::get('laporan/absensi/{attendance}/{event}/foto', [AttendanceReportController::class, 'photo'])
        ->name('attendance.photo');

    // Impor/ekspor
    Route::prefix('impor-ekspor')->name('io.')->group(function () {
        Route::get('/', [ImportExportController::class, 'index'])->name('index');
        Route::get('ekspor/{dataset}', [ImportExportController::class, 'export'])->name('export');
        Route::get('template/{dataset}', [ImportExportController::class, 'template'])->name('template');
        Route::post('pratinjau', [ImportExportController::class, 'preview'])->name('preview');
        Route::post('terapkan', [ImportExportController::class, 'commit'])->name('commit');
    });

    // Pengaturan toko
    Route::get('toko', [StoreSettingsController::class, 'edit'])->name('store.edit');
    Route::put('toko', [StoreSettingsController::class, 'update'])->name('store.update');
    Route::get('toko/lifecycle-impact', [StoreLifecycleController::class, 'impact'])
        ->middleware('throttle:10,1')->name('store.lifecycle-impact');
    Route::post('toko/reset-laporan', [StoreLifecycleController::class, 'reportReset'])
        ->middleware('throttle:2,1')->name('store.report-reset');
    Route::post('toko/reset-permanen', [StoreLifecycleController::class, 'hardReset'])
        ->middleware('throttle:2,1')->name('store.hard-reset');
    Route::delete('toko/hapus-permanen', [StoreLifecycleController::class, 'deletePermanent'])
        ->middleware('throttle:2,1')->name('store.delete-permanent');
    Route::get('toko/struk-qris', [StoreReceiptSettingsController::class, 'edit'])->name('store.receipt-settings.edit');
    Route::post('toko/struk-qris', [StoreReceiptSettingsController::class, 'update'])->name('store.receipt-settings.update');
    Route::put('toko/struk-qris', [StoreReceiptSettingsController::class, 'update']);
    Route::get('toko/pengaturan-pos', [PosCheckoutSettingsController::class, 'edit'])->name('store.checkout-settings.edit');
    Route::put('toko/pengaturan-pos', [PosCheckoutSettingsController::class, 'update'])->name('store.checkout-settings.update');
    Route::post('toko/voucher', [PosCheckoutSettingsController::class, 'storeVoucher'])->name('store.vouchers.store');
    Route::put('toko/voucher/{voucher}', [PosCheckoutSettingsController::class, 'updateVoucher'])->name('store.vouchers.update');
    Route::delete('toko/voucher/{voucher}', [PosCheckoutSettingsController::class, 'deleteVoucher'])->name('store.vouchers.delete');

    // Anggota toko — hanya pemilik yang boleh menambah akun kasir.
    Route::get('toko/anggota', [StoreMemberController::class, 'index'])->name('store.members.index');
    Route::post('toko/anggota', [StoreMemberController::class, 'store'])->name('store.members.store');
    // Multipart pada PHP tidak diparse untuk PUT; gunakan POST terpisah.
    Route::post('toko/anggota/{user}/ubah', [StoreMemberController::class, 'update'])->name('store.members.update');
    Route::get('toko/anggota/{user}/foto', [StoreMemberController::class, 'photo'])->name('store.members.photo');
});
