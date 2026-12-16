<?php

use App\Http\Controllers\Web\Admin\AdminDashboardController;
use App\Http\Controllers\Web\Admin\AdminDonationController;
use App\Http\Controllers\Web\Admin\AdminDonationSettingsController;
use App\Http\Controllers\Web\Admin\AdminStoreController;
use App\Http\Controllers\Web\Admin\AdminStoreDataController;
use App\Http\Controllers\Web\Admin\AdminStoreImportController;
use App\Http\Controllers\Web\Admin\AdminStoreLifecycleController;
use App\Http\Controllers\Web\Admin\AdminStoreReportLifecycleController;
use App\Http\Controllers\Web\Admin\AdminSubscriptionController;
use App\Http\Controllers\Web\Admin\AdminSyncController;
use App\Http\Controllers\Web\Admin\AdminUserController;
use App\Http\Controllers\Web\Admin\AdminUserLifecycleController;
use App\Http\Controllers\Web\Admin\AdminGlobalSearchController;
use App\Http\Middleware\RecordPlatformAdminActivity;
use App\Http\Middleware\EnsureOnboardingComplete;
use Illuminate\Support\Facades\Route;

/*
 * Area platform (lintas toko). Sengaja TANPA middleware 'store': halaman di
 * sini membaca lintas tenant dan melakukannya secara eksplisit dengan
 * withoutGlobalScope(StoreScope::class) di query masing-masing.
 */
Route::middleware(['auth', EnsureOnboardingComplete::class, 'superadmin', RecordPlatformAdminActivity::class])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/', AdminDashboardController::class)->name('dashboard');
        Route::get('pencarian', AdminGlobalSearchController::class)
            ->middleware('throttle:30,1')->name('dashboard.search');

        Route::get('langganan', [AdminSubscriptionController::class, 'index'])->name('subscriptions.index');
        Route::put('langganan/harga', [AdminSubscriptionController::class, 'updatePrice'])->name('subscriptions.price');
        Route::post('pengguna/{user}/langganan', [AdminSubscriptionController::class, 'storeGrant'])
            ->middleware('throttle:10,1')->name('subscriptions.grants.store');
        Route::patch('langganan/{grant}', [AdminSubscriptionController::class, 'updateGrant'])
            ->middleware('throttle:10,1')->name('subscriptions.grants.update');
        Route::post('langganan/{grant}/cabut', [AdminSubscriptionController::class, 'revokeGrant'])
            ->middleware('throttle:10,1')->name('subscriptions.grants.revoke');

        Route::get('toko', [AdminStoreController::class, 'index'])->name('stores.index');
        Route::get('toko/{store}', [AdminStoreController::class, 'show'])->name('stores.show');
        Route::get('toko/{store}/laporan/data', [AdminStoreDataController::class, 'report'])
            ->middleware('throttle:30,1')->name('stores.report');
        Route::get('toko/{store}/reset-laporan/dampak', [AdminStoreReportLifecycleController::class, 'impact'])
            ->middleware('throttle:10,1')->name('stores.report-reset.impact');
        Route::post('toko/{store}/reset-laporan', [AdminStoreReportLifecycleController::class, 'reset'])
            ->middleware('throttle:2,1')->name('stores.report-reset');
        Route::get('toko/{store}/ekspor', [AdminStoreDataController::class, 'exportAll'])
            ->middleware('throttle:5,1')->name('stores.export');
        Route::post('toko/{store}/impor/pratinjau', [AdminStoreImportController::class, 'preview'])
            ->middleware('throttle:10,1')->name('stores.import.preview');
        Route::get('toko/{store}/impor/template/{dataset}', [AdminStoreImportController::class, 'template'])
            ->middleware('throttle:30,1')->name('stores.import.template');
        Route::post('toko/{store}/impor/terapkan', [AdminStoreImportController::class, 'commit'])
            ->middleware('throttle:5,1')->name('stores.import.commit');
        Route::get('toko/{store}/lifecycle-impact', [AdminStoreLifecycleController::class, 'impact'])->name('stores.lifecycle-impact');
        Route::post('toko/{store}/reset-permanen', [AdminStoreLifecycleController::class, 'hardReset'])
            ->middleware('throttle:2,1')->name('stores.hard-reset');
        Route::delete('toko/{store}/hapus-permanen', [AdminStoreLifecycleController::class, 'deletePermanent'])
            ->middleware('throttle:2,1')->name('stores.delete-permanent');
        Route::post('toko/pembersihan/{purgeJob}/ulangi', [AdminStoreLifecycleController::class, 'retryCleanup'])
            ->middleware('throttle:3,1')->name('stores.purge.retry');
        Route::post('toko/{store}/arsipkan', [AdminStoreController::class, 'archive'])->name('stores.archive');
        Route::post('toko/{store}/toko-baru', [AdminStoreController::class, 'fresh'])->name('stores.fresh');
        Route::post('toko/{store}/alih-pemilik', [AdminStoreController::class, 'transferOwner'])->name('stores.transfer-owner');
        Route::post('toko/{store}/anggota/{user}/cabut', [AdminStoreController::class, 'revokeMember'])
            ->name('stores.members.revoke');

        Route::get('pengguna', [AdminUserController::class, 'index'])->name('users.index');
        Route::post('pengguna', [AdminUserController::class, 'store'])->name('users.store');
        Route::post('pengguna/{user}/status', [AdminUserLifecycleController::class, 'setStatus'])->name('users.status');
        Route::post('pengguna/{user}/reset-password', [AdminUserLifecycleController::class, 'sendPasswordReset'])
            ->middleware('throttle:5,1')->name('users.password-reset');
        Route::post('pengguna/{user}/password-sementara', [AdminUserLifecycleController::class, 'setTemporaryPassword'])
            ->middleware('throttle:5,1')->name('users.password-temporary');
        Route::get('pengguna/{user}/hapus-permanen/impact', [AdminUserLifecycleController::class, 'deletionImpact'])
            ->middleware('throttle:admin-user-deletion-impact')->name('users.deletion-impact');
        Route::delete('pengguna/{user}/hapus-permanen', [AdminUserLifecycleController::class, 'deletePermanently'])
            ->middleware('throttle:admin-user-deletion-confirm')->name('users.delete-permanent');
        Route::post('pengguna/pembersihan/{purge}/ulangi', [AdminUserLifecycleController::class, 'retryPurge'])
            ->middleware('throttle:admin-user-deletion-cleanup')->name('users.purge.retry');
        Route::post('pengguna/{user}/superadmin', [AdminUserController::class, 'toggleSuperadmin'])
            ->name('users.superadmin');

        Route::get('sync', AdminSyncController::class)->name('sync.index');

        Route::get('donasi', [AdminDonationController::class, 'index'])->name('donations.index');
        Route::put('donasi/{donation}', [AdminDonationController::class, 'update'])->name('donations.update');
        Route::get('donasi/ekspor/csv', [AdminDonationController::class, 'export'])->name('donations.export');

        Route::get('donasi/pengaturan', [AdminDonationSettingsController::class, 'edit'])
            ->name('donations.settings');
        // POST, bukan PUT: formulirnya mengunggah gambar QRIS, dan PHP tidak
        // mengurai multipart pada request PUT.
        Route::post('donasi/pengaturan', [AdminDonationSettingsController::class, 'update'])
            ->name('donations.settings.update');
    });
