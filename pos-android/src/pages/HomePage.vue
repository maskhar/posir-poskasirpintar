<script setup lang="ts">
import { RouterLink } from 'vue-router'
import {
  ShoppingCart, Package, Receipt, Wallet, Printer, UserCog,
  CalendarClock, BarChart3, ArrowRight,
} from 'lucide-vue-next'

const menu = [
  { to: '/pos', label: 'Kasir', desc: 'Penjualan baru', icon: ShoppingCart },
  { to: '/products', label: 'Produk', desc: 'Kelola barang', icon: Package },
  { to: '/transactions', label: 'Transaksi', desc: 'Riwayat penjualan', icon: Receipt },
  { to: '/cashflow', label: 'Cashflow', desc: 'Arus kas', icon: Wallet },
  { to: '/reports', label: 'Laporan', desc: 'Ringkasan & grafik', icon: BarChart3 },
  { to: '/cashier', label: 'Sesi Kasir', desc: 'Buka & tutup sesi', icon: CalendarClock },
  { to: '/printer', label: 'Printer', desc: 'Cetak struk', icon: Printer },
  { to: '/settings', label: 'Akun & Setelan', desc: 'Profil, PIN, dan toko', icon: UserCog },
]
</script>

<template>
  <div class="min-h-full bg-background px-4 pb-8 pt-[max(1.5rem,env(safe-area-inset-top))] text-foreground md:px-7 md:pt-8">
    <div class="mx-auto max-w-7xl">
      <header class="mb-6 flex items-center justify-between gap-4 md:mb-8">
        <div class="flex min-w-0 items-center gap-3">
          <div class="flex size-14 shrink-0 items-center justify-center overflow-hidden rounded-2xl">
            <img src="/logo-posir.svg" alt="Logo POSIR" class="size-full object-contain" />
          </div>
          <div class="min-w-0">
            <p class="truncate text-2xl font-extrabold leading-tight">POSIR</p>
            <p class="truncate text-sm text-muted-foreground">Pos Kasir Pintar</p>
          </div>
        </div>
        <RouterLink to="/settings" aria-label="Akun dan setelan" class="flex size-12 shrink-0 items-center justify-center rounded-full bg-accent text-sm font-bold text-accent-foreground transition hover:bg-secondary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring">
          POS
        </RouterLink>
      </header>

      <div class="grid gap-4">
        <section class="relative isolate flex min-h-52 items-center overflow-hidden rounded-3xl bg-gradient-to-br from-lime-400 via-lime-500 to-green-600 p-7 text-hero-foreground md:min-h-56 md:p-9">
          <div class="pointer-events-none absolute -bottom-32 -right-24 size-72 rounded-full bg-green-900/80" aria-hidden="true" />
          <div class="pointer-events-none absolute -bottom-36 right-12 size-64 rounded-full bg-lime-300/70" aria-hidden="true" />
          <div class="pointer-events-none absolute -right-20 -top-28 size-64 rounded-full bg-lime-200/50" aria-hidden="true" />
          <div class="relative z-10">
            <h1 class="mb-5 text-3xl font-extrabold leading-tight md:text-4xl">Mulai transaksi</h1>
            <RouterLink to="/pos" class="inline-flex min-h-12 items-center gap-4 rounded-full bg-white px-6 py-2 font-bold text-foreground transition hover:bg-secondary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring">
              Buka kasir <ArrowRight class="size-5" aria-hidden="true" />
            </RouterLink>
          </div>
        </section>
      </div>

      <section class="mt-8 md:mt-10" aria-labelledby="menu-utama">
        <h2 id="menu-utama" class="mb-4 text-2xl font-extrabold md:text-3xl">Menu Utama</h2>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
          <RouterLink v-for="item in menu" :key="item.to" :to="item.to" class="group flex min-h-40 flex-col justify-between rounded-2xl border border-border bg-card p-4 text-card-foreground transition hover:border-primary hover:shadow-md active:scale-[.98] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring md:min-h-44 md:p-5">
            <div class="flex size-12 items-center justify-center rounded-2xl bg-accent text-accent-foreground transition-transform group-hover:scale-105">
              <component :is="item.icon" class="size-6" aria-hidden="true" />
            </div>
            <div>
              <p class="text-base font-bold leading-tight">{{ item.label }}</p>
              <p class="mt-1 text-sm leading-snug text-muted-foreground">{{ item.desc }}</p>
            </div>
          </RouterLink>
        </div>
      </section>
    </div>
  </div>
</template>
