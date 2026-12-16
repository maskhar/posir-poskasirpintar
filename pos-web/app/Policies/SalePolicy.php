<?php

namespace App\Policies;

use App\Models\Sale;
use App\Models\User;
use App\Policies\Concerns\ChecksStoreOwnership;

class SalePolicy
{
    use ChecksStoreOwnership;

    public function viewAny(User $user): bool
    {
        return $this->memberOfCurrentStore($user) && $user->can('reports.view');
    }

    public function view(User $user, Sale $sale): bool
    {
        return $this->ownsRow($user, $sale) && $user->can('reports.view');
    }

    /**
     * Daftar dan detail transaksi pada dashboard web memuat nilai penjualan
     * seluruh toko. Kasir memakai riwayat transaksi lewat APK POS.
     */
    public function viewReports(User $user): bool
    {
        return $this->memberOfCurrentStore($user) && $user->can('reports.view');
    }

    /** POS access is distinct from report access; cashiers may sell without revenue reports. */
    public function usePos(User $user): bool
    {
        return $this->memberOfCurrentStore($user) && $user->can('pos.use');
    }

    /** POS web and Android may create sales; reporting access remains separate. */
    public function create(User $user): bool
    {
        return $this->usePos($user);
    }

    /**
     * Membatalkan transaksi = koreksi pembukuan, bukan pekerjaan kasir harian.
     */
    public function void(User $user, Sale $sale): bool
    {
        return $this->ownsRow($user, $sale) && $user->can('sale.void');
    }
}
