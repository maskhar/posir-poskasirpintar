<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ArrowRight, Building2, Loader2, LogOut, RefreshCcw, ShieldAlert } from 'lucide-vue-next'
import { useAccountStore } from '@/stores/account'
import { useSyncStore } from '@/stores/sync'
import { SyncEngine } from '@/services/sync/SyncEngine'
import { describeStoreSelectionError } from '@/services/auth/storeSelectionError'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'

const account = useAccountStore()
const sync = useSyncStore()
const router = useRouter()
const selecting = ref<string | null>(null)
const refreshing = ref(false)
const actionError = ref<string | null>(null)

onMounted(async () => {
  if (!account.isAuthenticated || account.isRecoveryRequired) return void router.replace('/connect')
  if (account.isOnboardingPending) return void router.replace('/onboarding')
  if (!account.storeSelectionRequired) return void router.replace('/')
  await refresh()
})

async function refresh() {
  if (refreshing.value) return
  refreshing.value = true
  try { await account.refreshStores() } finally { refreshing.value = false }
}

async function choose(id: string | number) {
  if (selecting.value) return
  actionError.value = null
  account.error = null
  selecting.value = String(id)
  try {
    if (!(await account.selectStore(String(id)))) {
      if (!account.error) actionError.value = 'Toko belum dapat dipilih. Muat ulang daftar toko lalu coba kembali.'
      return
    }
    await router.replace('/')
    // Store access is confirmed. Initial sync starts in the background so a
    // slow connection cannot make the selection button appear unresponsive.
    void sync.start().catch((error) => {
      sync.lastError = error instanceof Error ? error.message : String(error)
      sync.status = 'error'
    })
  } catch (error) {
    actionError.value = describeStoreSelectionError(error)
  } finally {
    selecting.value = null
  }
}

async function leave() {
  if (selecting.value) return
  actionError.value = ''
  selecting.value = 'logout'
  try {
    await sync.refreshPending()
    const hasUnsentChanges = sync.pending > 0 || sync.failedCount > 0 || sync.evidencePending > 0
    if (account.isRecoveryRequired && hasUnsentChanges) {
      account.error = 'Data lokal perlu akun dan outlet asal. Sesi tidak dikeluarkan; masuk kembali dengan akun asal untuk melanjutkan pemulihan.'
      await router.replace('/connect')
      return
    }
    // Owner session may have a previous outlet selected only in metadata.
    // Re-enter that source before flushing, never sync its queue under a new
    // account or destination outlet.
    if (!account.isRecoveryRequired && !account.currentStoreId
      && account.previousStoreId
      && account.previousUserId === String(account.user?.id ?? '')
      && account.stores.some((store) => String(store.id) === account.previousStoreId)) {
      if (!(await account.selectStore(account.previousStoreId))) {
        actionError.value = account.error ?? 'Outlet asal belum dapat dibuka; data tetap tersimpan.'
        return
      }
    }
    if (account.currentStoreId && !account.isRecoveryRequired) {
      await sync.flushBeforeLogout()
    }
    if (!account.currentStoreId && hasUnsentChanges) {
      actionError.value = 'Antrean belum dapat dipasangkan ke outlet asal. Sesi dan data tetap tersimpan; pilih akun/outlet asal dahulu.'
      return
    }
    await SyncEngine.duringOutletTransition(async () => {
      await sync.stop()
      await account.logout()
    })
    await router.replace('/connect')
  } catch (error) {
    actionError.value = error instanceof Error ? error.message : 'Belum dapat keluar dengan aman. Data tetap tersimpan.'
  } finally {
    selecting.value = null
  }
}
</script>

<template>
  <div class="min-h-dvh bg-background px-4 pb-[max(32px,env(safe-area-inset-bottom))] pt-[max(24px,env(safe-area-inset-top))] sm:px-8">
    <div class="mx-auto w-full max-w-3xl space-y-6 py-4 sm:py-10">
      <header class="flex items-start justify-between gap-4">
        <div class="space-y-2">
          <p class="text-sm font-semibold text-primary">POSIR · PILIH TOKO</p>
          <h1 class="text-2xl font-semibold text-foreground sm:text-3xl">Toko mana yang akan dibuka?</h1>
          <p class="text-sm leading-relaxed text-muted-foreground">Pilih toko sebelum kasir dan sinkronisasi dimulai. Meski hanya satu toko, pilih secara langsung supaya data perangkat tidak masuk ke toko lain.</p>
        </div>
        <Button variant="outline" class="min-h-12 shrink-0" aria-label="Keluar dari akun" @click="leave"><LogOut class="size-5" aria-hidden="true" /></Button>
      </header>

      <div v-if="account.error" class="flex items-start gap-3 rounded-xl border border-destructive/50 bg-destructive/10 p-4 text-sm text-destructive" role="alert">
        <ShieldAlert class="size-5 shrink-0" aria-hidden="true" /><p>{{ account.error }}</p>
      </div>
      <div v-if="actionError" class="flex items-start gap-3 rounded-xl border border-destructive/50 bg-destructive/10 p-4 text-sm text-destructive" role="alert" aria-live="assertive">
        <ShieldAlert class="size-5 shrink-0" aria-hidden="true" />
        <div class="space-y-1">
          <p class="font-semibold">Toko belum berhasil dibuka</p>
          <p>{{ actionError }}</p>
          <p class="text-foreground">Jangan uninstall atau hapus data aplikasi. Perbaiki masalah di atas, lalu coba lagi.</p>
        </div>
      </div>
      <div v-if="account.previousStoreId" class="rounded-xl border border-warning/40 bg-warning/10 p-4 text-sm leading-relaxed text-foreground" role="status">
        Data lokal terakhir berasal dari outlet ID {{ account.previousStoreId }}. Jika Anda memilih outlet lain, aplikasi akan mencoba menyinkronkan outlet asal lebih dahulu. Perpindahan hanya dilanjutkan setelah antrean transaksi dan bukti pembayaran aman; jika belum selesai, data tetap tersimpan.
      </div>

      <div class="flex items-center justify-between gap-3">
        <p class="text-sm font-semibold text-foreground">Toko yang bisa diakses</p>
        <Button variant="outline" class="min-h-12 gap-2" :disabled="refreshing || !!selecting" @click="refresh">
          <Loader2 v-if="refreshing" class="size-4 animate-spin" aria-hidden="true" /><RefreshCcw v-else class="size-4" aria-hidden="true" /> Muat ulang
        </Button>
      </div>

      <div v-if="account.stores.length" class="grid gap-3 sm:grid-cols-2">
        <Card v-for="store in account.stores" :key="String(store.id)" class="border-border">
          <CardContent class="flex h-full flex-col justify-between gap-5 p-5">
            <div class="flex items-start gap-3">
              <div class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary"><Building2 class="size-6" aria-hidden="true" /></div>
              <div class="min-w-0 space-y-1">
                <h2 class="break-words text-base font-semibold">{{ store.name }}</h2>
                <p class="text-sm capitalize text-muted-foreground">{{ store.role }} · ID {{ store.id }}</p>
              </div>
            </div>
            <Button class="min-h-12 w-full gap-2" :disabled="!!selecting || refreshing" :aria-busy="selecting === String(store.id)" @click="choose(store.id)">
              <Loader2 v-if="selecting === String(store.id)" class="size-4 animate-spin" aria-hidden="true" />
              <ArrowRight v-else class="size-4" aria-hidden="true" />
              {{ selecting === String(store.id) ? (String(store.id) === account.previousStoreId ? 'Membuka outlet asal…' : 'Menyinkronkan & membuka…') : 'Buka toko ini' }}
            </Button>
          </CardContent>
        </Card>
      </div>
      <div v-else class="rounded-xl border border-border bg-card p-5 text-sm text-muted-foreground">
        Tidak ada toko aktif untuk akun ini. Periksa koneksi, muat ulang, atau hubungi Owner/pengelola platform. Data perangkat tidak dihapus.
      </div>
    </div>
  </div>
</template>
