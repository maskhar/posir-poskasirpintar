<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3'
import { LogOut, ShieldAlert, Store } from '@lucide/vue'
import GuestLayout from '@/Layouts/GuestLayout.vue'
import Button from '@/Components/ui/Button.vue'

defineProps<{ canCreateStore: boolean }>()
</script>

<template>
  <GuestLayout>
    <div class="flex flex-1 items-center justify-center px-4 py-10 sm:px-6" aria-labelledby="unavailable-title">
      <section class="w-full max-w-lg rounded-2xl border border-border bg-surface-raised p-6 shadow-sm sm:p-8">
        <div class="mb-5 grid size-12 place-items-center rounded-xl bg-warning-soft text-warning" aria-hidden="true">
          <ShieldAlert class="size-6" />
        </div>
        <h1 id="unavailable-title" class="text-xl font-semibold text-ink">Akun belum punya toko aktif</h1>
        <p class="mt-3 text-sm leading-6 text-ink-muted">
          Akun ini belum memiliki akses ke toko yang aktif. Minta Owner atau Superadmin
          untuk memberi akses toko, atau buat toko baru jika akun memenuhi syarat.
        </p>
        <p class="mt-2 text-sm leading-6 text-ink-muted">
          Toko baru mulai kosong dan terpisah. Data toko lama tidak dipulihkan atau dibuka kembali.
        </p>
        <section v-if="canCreateStore" class="mt-6 space-y-4 rounded-xl border border-border p-4">
          <h2 class="flex items-center gap-2 text-sm font-semibold text-ink"><Store class="size-4" /> Buat toko baru</h2>
          <p class="text-sm leading-6 text-ink-muted">
            Lengkapi nama, alamat, dan nomor telepon toko. Identitas usaha Owner tetap digunakan; produk serta transaksi toko lain tidak disalin.
          </p>
          <Link
            :href="route('stores.create')"
            class="inline-flex min-h-11 items-center justify-center rounded-xl bg-brand px-4 text-sm font-medium text-brand-ink transition hover:opacity-90 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
          >
            Isi detail toko
          </Link>
        </section>
        <p v-else class="mt-4 rounded-xl bg-surface-sunken p-3 text-sm text-ink-muted">
          Pembuatan toko mandiri saat ini tidak tersedia. Hubungi Superadmin untuk mengaktifkan akses.
        </p>
        <div class="mt-6 flex flex-wrap gap-3">
          <Link
            :href="route('account.password.edit')"
            class="inline-flex min-h-11 items-center justify-center rounded-xl border border-border-strong bg-surface-raised px-4 text-sm font-medium text-ink transition hover:bg-surface-sunken focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
          >
            Ubah password
          </Link>
          <Button variant="ghost" @click="router.post(route('logout'))">
            <LogOut class="size-4" aria-hidden="true" /> Keluar
          </Button>
        </div>
      </section>
    </div>
  </GuestLayout>
</template>
