<script setup lang="ts">
import { ref, computed } from 'vue'
import { useRouter } from 'vue-router'
import { storeToRefs } from 'pinia'
import { AlertCircle, Loader2, LogOut, ShieldAlert } from 'lucide-vue-next'
import BottomSheet from '@/components/common/BottomSheet.vue'
import { Button } from '@/components/ui/button'
import { useAccountStore } from '@/stores/account'
import { useSyncStore } from '@/stores/sync'
import { SyncEngine } from '@/services/sync/SyncEngine'
import {
  LegacyCredentialRemovalError,
  SecureCredentialUnavailableError,
} from '@/services/auth/accountCredentials'

const router = useRouter()
const account = useAccountStore()
const sync = useSyncStore()
const { pending, failedCount, evidencePending } = storeToRefs(sync)
const unsentChanges = computed(() => pending.value + failedCount.value + evidencePending.value)
const open = ref(false)
const busy = ref(false)
const checking = ref(false)
const countsUnavailable = ref(false)
const logoutError = ref('')

async function askLogout() {
  if (busy.value || checking.value) return
  open.value = true
  checking.value = true
  countsUnavailable.value = false
  logoutError.value = ''
  try {
    await sync.refreshPending()
  } catch {
    countsUnavailable.value = true
  } finally {
    checking.value = false
  }
}

async function confirmLogout() {
  if (busy.value || checking.value) return
  busy.value = true
  logoutError.value = ''
  try {
    await sync.refreshPending()
    if (account.isRecoveryRequired && (pending.value || failedCount.value || evidencePending.value)) {
      throw new Error('Data lokal berasal dari akun/outlet asal. Tetap di pemulihan dan masuk kembali dengan akun asal; sesi belum dikeluarkan dan data tidak dihapus.')
    }
    // Flush while source account/outlet is still active. Entering the outlet
    // transition barrier first would pause sync and deadlock this request.
    if (account.currentStoreId && !account.isRecoveryRequired) {
      await sync.flushBeforeLogout()
    }
    await SyncEngine.duringOutletTransition(async () => {
      await sync.stop()
      // Data cache tetap ada di perangkat; hanya sesi yang dilepas.
      await account.logout()
    })
    open.value = false
    await router.replace('/connect')
  } catch (error) {
    if (!account.isAuthenticated) {
      open.value = false
      await router.replace('/connect')
      return
    }
    logoutError.value = error instanceof SecureCredentialUnavailableError
      || error instanceof LegacyCredentialRemovalError
      ? 'Gagal keluar dengan aman. Kredensial perangkat belum dihapus.'
      : error instanceof Error ? error.message : 'Gagal keluar. Coba lagi.'
    account.error = logoutError.value
    if (account.isAuthenticated && sync.status === 'disabled') {
      try { await sync.start() } catch { /* Status sinkronisasi tetap terlihat di halaman akun. */ }
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Button type="button" variant="outline" class="min-h-12 w-full text-destructive" @click="askLogout">
    <LogOut class="size-4" aria-hidden="true" /> Keluar dari akun
  </Button>

  <BottomSheet :open="open" title="Keluar dari akun?" @update:open="(value: boolean) => { if (!busy) open = value }">
    <div class="space-y-4 p-5">
      <p class="text-sm leading-relaxed text-muted-foreground">
        Data transaksi lokal tidak dihapus saat keluar. Jika outlet aktif memiliki antrean, aplikasi mencoba menyinkronkannya lebih dahulu.
      </p>
      <div v-if="checking" class="flex items-center gap-2 text-sm text-muted-foreground" role="status">
        <Loader2 class="size-4 animate-spin" aria-hidden="true" /> Memeriksa antrean lokal…
      </div>
      <div v-else-if="countsUnavailable" class="flex items-start gap-2 rounded-xl border border-warning/40 bg-warning/10 p-3 text-sm" role="alert">
        <ShieldAlert class="mt-0.5 size-5 shrink-0 text-warning" aria-hidden="true" />
        Status antrean belum dapat diperiksa. Data tetap tersimpan; masuk kembali dengan akun dan outlet asal untuk memeriksanya.
      </div>
      <div v-else-if="unsentChanges > 0" class="space-y-2 rounded-xl border border-warning/40 bg-warning/10 p-3 text-sm" role="alert">
        <p class="font-semibold">Ada data yang belum tersinkron</p>
        <p>{{ pending }} perubahan antre · {{ failedCount }} gagal · {{ evidencePending }} bukti pembayaran antre.</p>
        <p v-if="account.currentStoreId && !account.isRecoveryRequired">Aplikasi akan mencoba mengirim antrean saat Anda konfirmasi. Jika gagal, akun tetap masuk dan data tetap tersimpan.</p>
        <p v-else>Antrean hanya dapat dikirim setelah outlet asal dipilih dengan akun yang berhak. Data tetap tersimpan; jangan hapus data aplikasi.</p>
      </div>
      <p v-else class="text-sm text-muted-foreground" role="status">Tidak ada antrean perubahan atau bukti pembayaran lokal.</p>
      <p v-if="logoutError" class="flex items-start gap-2 text-sm text-destructive" role="alert">
        <AlertCircle class="mt-0.5 size-4 shrink-0" aria-hidden="true" />{{ logoutError }}
      </p>
      <div class="grid grid-cols-2 gap-2">
        <Button type="button" variant="outline" class="min-h-12" :disabled="busy" @click="open = false">Batal</Button>
        <Button type="button" variant="destructive" class="min-h-12" :disabled="busy || checking" @click="confirmLogout">
          <Loader2 v-if="busy" class="size-4 animate-spin" aria-hidden="true" />
          {{ busy ? 'Memeriksa sinkronisasi…' : unsentChanges > 0 && account.currentStoreId ? 'Sinkronkan lalu keluar' : 'Ya, keluar' }}
        </Button>
      </div>
    </div>
  </BottomSheet>
</template>
