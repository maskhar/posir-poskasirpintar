<?php

namespace App\Providers;

use App\Contracts\GoogleTokenVerifier;
use App\Models\User;
use App\Services\Google\GoogleClientVerifier;
use Google\Client as GoogleClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(GoogleClient::class, function () {
            $client = new GoogleClient;
            $client->setClientId((string) config('services.google.client_id'));

            return $client;
        });

        $this->app->bind(GoogleTokenVerifier::class, GoogleClientVerifier::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Superadmin lolos semua policy & permission. Mengembalikan null (bukan
        // false) untuk user biasa supaya pemeriksaan lain tetap berjalan —
        // termasuk Gate::before milik spatie yang mengecek permission.
        Gate::before(fn (User $user) => $user->isSuperadmin() ? true : null);

        // Throttle numerik Laravel memakai key user yang sama untuk semua rute.
        // Pratinjau tidak boleh menghabiskan jatah konfirmasi hapus permanen.
        RateLimiter::for('admin-user-deletion-impact', fn (Request $request) =>
            Limit::perMinute(10)->by('admin-user-deletion-impact|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('admin-user-deletion-confirm', fn (Request $request) =>
            Limit::perMinute(2)->by('admin-user-deletion-confirm|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('admin-user-deletion-cleanup', fn (Request $request) =>
            Limit::perMinute(3)->by('admin-user-deletion-cleanup|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
    }
}
