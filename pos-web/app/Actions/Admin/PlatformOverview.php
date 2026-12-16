<?php

namespace App\Actions\Admin;

use App\Models\Donation;
use App\Models\OwnerSubscriptionGrant;
use App\Models\PlatformAdminActivity;
use App\Models\PlatformSubscriptionSetting;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Scopes\StoreScope;
use App\Models\Store;
use App\Models\User;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Angka-angka lintas toko untuk halaman ringkasan superadmin.
 *
 * Setiap query entity sync di sini WAJIB melepas StoreScope secara eksplisit.
 * Scope itu fail-open (tanpa toko aktif ia tidak membatasi apa pun), jadi
 * tanpa `withoutGlobalScope` hasilnya kebetulan benar — dan "kebetulan benar"
 * akan diam-diam berubah jadi salah begitu ada yang menyetel toko aktif.
 *
 * Pemotongan bulan dilakukan di PHP dengan zona tampilan, sama seperti semua
 * laporan lain: tidak ada SQL khusus driver untuk epoch ms.
 */
class PlatformOverview
{
    private const MONTHS = 12;

    /** @return array<string,mixed> */
    public function handle(): array
    {
        $months = $this->monthKeys();

        return [
            'kpi' => $this->kpi(),
            'growth' => $this->growth($months),
            'revenue' => $this->revenue($months),
            'donations' => $this->donations($months),
            'recent_stores' => $this->recentStores(),
            'recent_donations' => $this->recentDonations(),
            'subscription_summary' => $this->subscriptionSummary(),
            'followups' => $this->followups(),
            'recent_activity' => $this->recentPlatformActivity(),
        ];
    }

    /** @return array<string,int> */
    private function subscriptionSummary(): array
    {
        $now = now();
        $active = OwnerSubscriptionGrant::query()
            ->where('status', 'active')
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>=', $now);

        return [
            'annual_price' => (int) (PlatformSubscriptionSetting::query()->value('annual_price') ?? 99000),
            'active_outlets' => Store::query()->whereNull('archived_at')->count(),
            'archived_outlets' => Store::query()->whereNotNull('archived_at')->count(),
            'owners' => (int) DB::table('stores')
                ->whereNotNull('owner_id')
                ->whereNull('archived_at')
                ->distinct()
                ->count('owner_id'),
            'active_grants' => (clone $active)->count(),
            'expiring_grants' => (clone $active)
                ->where('ends_at', '<=', $now->copy()->addDays(30))
                ->count(),
            'expired_grants' => OwnerSubscriptionGrant::query()
                ->where('status', 'active')
                ->where('ends_at', '<', $now)
                ->count(),
            // Grants are manual entitlements, not proof of a collected payment.
            'granted_slots' => (int) (clone $active)->sum('slots'),
        ];
    }

    /** @return array<string,int> */
    private function followups(): array
    {
        $superadminIds = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', User::SUPERADMIN_ROLE)
            ->where('model_has_roles.model_type', User::class)
            ->pluck('model_has_roles.model_id');

        return [
            'pending_onboarding' => User::query()
                ->where('onboarding_status', 'pending')
                ->whereNull('deactivated_at')
                ->count(),
            'accounts_without_outlet' => User::query()
                ->where('onboarding_status', 'completed')
                ->whereNull('deactivated_at')
                ->whereNotIn('id', $superadminIds)
                ->whereNotIn('id', Store::query()->whereNull('archived_at')->select('owner_id'))
                ->whereDoesntHave('stores', fn ($stores) => $stores->whereNull('stores.archived_at'))
                ->count(),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function recentPlatformActivity(): array
    {
        $activities = PlatformAdminActivity::query()
            ->latest('occurred_at')
            ->latest('id')
            ->limit(12)
            ->get();
        $actors = User::query()
            ->whereIn('id', $activities->pluck('actor_user_id')->filter()->unique())
            ->get(['id', 'name'])
            ->keyBy('id');

        return $activities->map(function (PlatformAdminActivity $activity) use ($actors): array {
            $actions = [
                'admin.subscriptions.grants.store' => 'grant_created',
                'admin.subscriptions.grants.update' => 'grant_updated',
                'admin.subscriptions.grants.revoke' => 'grant_revoked',
                'admin.subscriptions.price' => 'price_updated',
                'admin.users.store' => 'owner_created',
                'admin.users.status' => 'user_status_changed',
                'admin.users.password-reset' => 'user_password_reset_sent',
                'admin.users.password-temporary' => 'user_temporary_password_set',
                'admin.users.superadmin' => 'user_superadmin_changed',
                'admin.users.delete-permanent' => 'user_deleted',
                'admin.stores.archive' => 'store_archived',
                'admin.stores.fresh' => 'store_recreated',
                'admin.stores.transfer-owner' => 'store_owner_transferred',
                'admin.stores.hard-reset' => 'store_hard_reset',
                'admin.stores.delete-permanent' => 'store_deleted',
                'admin.stores.import.commit' => 'store_imported',
                'admin.stores.import.preview' => 'store_import_previewed',
                'admin.stores.members.revoke' => 'store_access_revoked',
                'admin.stores.export' => 'data_exported',
                'admin.donations.export' => 'data_exported',
                'admin.donations.update' => 'donation_reviewed',
                'admin.donations.settings.update' => 'donation_settings_changed',
            ];
            $action = $actions[$activity->route_name] ?? str_replace('.', '_', $activity->route_name);
            $subject = match ($activity->subject_type) {
                'store' => 'Outlet #'.$activity->subject_id,
                'user' => 'Pengguna #'.$activity->subject_id,
                'owner_subscription_grant' => 'Grant langganan #'.$activity->subject_id,
                default => $activity->subject_id === null ? 'Platform' : 'Data #'.$activity->subject_id,
            };

            return [
                'id' => (string) $activity->id,
                'action' => $action,
                'actor' => $actors->get($activity->actor_user_id)?->name,
                'subject' => $subject,
                'occurred_at' => $activity->occurred_at?->toIso8601String(),
                'status' => 'completed',
            ];
        })->values()->all();
    }

    /** @return array<string,int> */
    private function kpi(): array
    {
        $sales = Sale::withoutGlobalScope(StoreScope::class)
            ->whereNull('deleted_at')
            ->where('status', 'completed');

        return [
            'stores' => Store::count(),
            'users' => User::count(),
            'products' => Product::withoutGlobalScope(StoreScope::class)->whereNull('deleted_at')->count(),
            'orders' => (clone $sales)->count(),
            'revenue' => (int) (clone $sales)->sum('total'),
            // Hanya yang sudah diterima superadmin: donasi yang masih menunggu
            // moderasi belum tentu nyata, jadi tidak ikut jadi angka ringkasan.
            'donation_amount' => (int) Donation::query()->approved()->sum('amount'),
            'donation_count' => Donation::query()->approved()->count(),
        ];
    }

    /**
     * Toko & pengguna baru per bulan. Dua seri, satuannya sama (jumlah) —
     * jadi cukup satu sumbu, tidak perlu (dan tidak boleh) dual-axis.
     *
     * @param  list<string>  $months
     * @return array<string,mixed>
     */
    private function growth(array $months): array
    {
        return [
            'months' => $months,
            'stores' => $this->countByMonth(Store::query()->pluck('created_at'), $months),
            'users' => $this->countByMonth(User::query()->pluck('created_at'), $months),
        ];
    }

    /**
     * Omzet seluruh platform per bulan. Dibaca lewat cursor supaya jumlah
     * transaksi yang besar tidak dimuat sekaligus ke memori.
     *
     * @param  list<string>  $months
     * @return array<string,mixed>
     */
    private function revenue(array $months): array
    {
        $buckets = array_fill_keys($months, 0);
        $since = CarbonImmutable::parse($months[0].'-01', DisplayTime::zone())->startOfMonth()->getTimestampMs();

        Sale::withoutGlobalScope(StoreScope::class)
            ->whereNull('deleted_at')
            ->where('status', 'completed')
            ->where('sold_at', '>=', $since)
            ->select(['sold_at', 'total'])
            ->cursor()
            ->each(function (Sale $sale) use (&$buckets) {
                $key = DisplayTime::toLocal((int) $sale->sold_at)->format('Y-m');

                if (array_key_exists($key, $buckets)) {
                    $buckets[$key] += (int) $sale->total;
                }
            });

        return ['months' => $months, 'values' => array_values($buckets)];
    }

    /**
     * @param  list<string>  $months
     * @return array<string,mixed>
     */
    private function donations(array $months): array
    {
        $buckets = array_fill_keys($months, 0);

        Donation::query()
            ->approved()
            ->get(['amount', 'created_at'])
            ->each(function (Donation $donation) use (&$buckets) {
                $key = $donation->created_at?->timezone(DisplayTime::zone())->format('Y-m');

                if ($key !== null && array_key_exists($key, $buckets)) {
                    $buckets[$key] += (int) $donation->amount;
                }
            });

        return ['months' => $months, 'values' => array_values($buckets)];
    }

    /** @return list<array<string,mixed>> */
    private function recentStores(): array
    {
        return Store::query()
            ->with('owner:id,name,email')
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn (Store $store) => [
                'id' => $store->id,
                'name' => $store->name,
                'owner' => $store->owner?->name,
                'created_at' => $store->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /** @return list<array<string,mixed>> */
    private function recentDonations(): array
    {
        return Donation::query()
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn (Donation $donation) => [
                'id' => $donation->id,
                'name' => $donation->publicName(),
                'amount' => $donation->amount,
                'channel' => $donation->channel,
                'status' => $donation->status,
                'created_at' => $donation->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Kunci bulan "Y-m" dari 11 bulan lalu sampai bulan ini.
     *
     * @return list<string>
     */
    private function monthKeys(): array
    {
        $start = DisplayTime::now()->startOfMonth()->subMonths(self::MONTHS - 1);

        return array_map(
            fn (int $offset) => $start->addMonths($offset)->format('Y-m'),
            range(0, self::MONTHS - 1),
        );
    }

    /**
     * @param  Collection<int,mixed>  $timestamps
     * @param  list<string>  $months
     * @return list<int>
     */
    private function countByMonth($timestamps, array $months): array
    {
        $buckets = array_fill_keys($months, 0);

        foreach ($timestamps as $timestamp) {
            if ($timestamp === null) {
                continue;
            }

            $key = CarbonImmutable::parse($timestamp)->timezone(DisplayTime::zone())->format('Y-m');

            if (array_key_exists($key, $buckets)) {
                $buckets[$key]++;
            }
        }

        return array_values($buckets);
    }
}
