<script setup lang="ts">
import { ref, computed, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { storeToRefs } from 'pinia'
import AppHeader from '@/components/layout/AppHeader.vue'
import BottomSheet from '@/components/common/BottomSheet.vue'
import ConnectAuthCard from '@/components/settings/ConnectAuthCard.vue'
import SyncStatusCard from '@/components/settings/SyncStatusCard.vue'
import AccountLogoutAction from '@/components/settings/AccountLogoutAction.vue'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Badge } from '@/components/ui/badge'
import { Loader2, Check, AlertCircle, Plus, Pencil, ShieldAlert, DatabaseBackup } from 'lucide-vue-next'
import { Capacitor } from '@capacitor/core'
import { useAccountStore } from '@/stores/account'
import { useSyncStore } from '@/stores/sync'
import { useSettingsStore } from '@/stores/settings'
import { ENV_GOOGLE_CLIENT_ID } from '@/services/api/config'
import { signInWithGoogle } from '@/services/auth/google'
import { assertPushResultMatchesSubmitted } from '@/services/sync/types'
import { acknowledgeLegacyImport, buildLegacySnapshot, saveLegacyBackup, type LegacySnapshot, type LegacySnapshotBatch } from '@/services/legacyImport.service'
import type { LegacyImportPreview } from '@/services/api/client'

const account = useAccountStore()
const router = useRouter()
const sync = useSyncStore()
const { isAuthenticated, user, stores, currentStoreId, status, error } =
  storeToRefs(account)
const { status: syncStatus, pending, failedChanges, failedCount, evidencePending, lastError, lastSyncedAt } =
  storeToRefs(sync)
const unsentChanges = computed(() => pending.value + failedCount.value + evidencePending.value)
const recoveryDescription = computed(() => {
  switch (account.recoveryReason) {
    case 'different_account':
      return 'Akun ini berbeda dari akun yang menyimpan data lokal. Keluar lalu masuk memakai akun asal pada toko yang sama.'
    case 'store_unavailable':
      return 'Akun ini tidak lagi punya akses ke toko asal. Hubungi Owner atau pengelola platform untuk memeriksa toko sebelum melanjutkan.'
    case 'owner_required':
      return 'Data POS lokal belum pernah ditautkan ke cloud. Keluar lalu masuk memakai akun Owner untuk menautkan toko dan menyinkronkan data.'
    case 'unknown_source':
      return 'Data lokal belum memiliki asal akun atau toko yang dapat diverifikasi. Pilih toko tujuan secara sadar lalu verifikasi Owner; sinkronisasi biasa tetap ditahan.'
    case 'incomplete_transition':
      return 'Penyimpanan sesi terhenti sebelum selesai. Data lokal tetap ada; keluar lalu masuk kembali memakai akun dan toko asal.'
    default:
      return 'Data lama perlu diperiksa sebelum perangkat dapat memakai akun ini.'
  }
})

const mode = ref<'login' | 'register'>('login')
const publicRegistrationEnabled = import.meta.env.VITE_PUBLIC_REGISTRATION_ENABLED === 'true'
const canCreateStore = computed(() => stores.value.some((store) => store.role === 'owner' || store.role === 'superadmin'))
const name = ref('')
const email = ref('')
const password = ref('')
const password2 = ref('')
const localError = ref('')
// Google native cuma jalan di aplikasi Android (butuh SHA-1 + OAuth client Android).
// Di web, sengaja dimatiin biar gak kena redirect_uri_mismatch — pakai email/password.
const isNative = Capacitor.isNativePlatform()
const hasGoogle = computed(() => !!ENV_GOOGLE_CLIENT_ID && isNative)

const legacyTargetId = ref('')
const legacyPassword = ref('')
const legacyAttestTarget = ref(false)
const legacyPreparing = ref(false)
const legacyCommitting = ref(false)
const legacySnapshot = ref<LegacySnapshot | null>(null)
const legacyPrepared = ref<{ batch: LegacySnapshotBatch; preview: LegacyImportPreview }[]>([])
const legacyPreviewError = ref('')
const legacyBackupSaved = ref(false)
const legacyConfirmOpen = ref(false)
const legacyProgress = ref(0)
const legacyTargetStores = computed(() => stores.value.filter((store) => store.role === 'owner'))
const legacyCanCommit = computed(() => legacyPrepared.value.length > 0
  && legacyPrepared.value.every(({ preview }) => preview.can_commit
    && !!preview.preview_token
    && String(preview.store.id) === legacyTargetId.value
    && preview.conflicts.length === 0
    && preview.blocked.length === 0))

function localId(value: string | null): number | null {
  if (!value || !/^\d+$/.test(value)) return null
  const parsed = Number(value)
  return Number.isSafeInteger(parsed) ? parsed : null
}

async function buildPreview(idToken?: string) {
  legacyPreviewError.value = ''
  if (!legacyTargetId.value || !legacyAttestTarget.value) {
    legacyPreviewError.value = 'Pilih toko tujuan dan konfirmasi kepemilikan data terlebih dahulu.'
    return
  }
  const target = legacyTargetStores.value.find((store) => String(store.id) === legacyTargetId.value)
  if (!target) {
    legacyPreviewError.value = 'Toko tujuan harus merupakan toko Owner pada akun ini.'
    return
  }
  if (!idToken && !legacyPassword.value) {
    legacyPreviewError.value = 'Masukkan password Owner atau lanjutkan verifikasi Google.'
    return
  }

  legacyPreparing.value = true
  legacyPrepared.value = []
  try {
    const snapshot = await buildLegacySnapshot({
      deviceId: useSettingsStore().deviceId,
      sourceUserId: account.previousUserId,
      sourceStoreId: account.previousStoreId,
    })
    legacySnapshot.value = snapshot
    if (snapshot.evidenceCount > 0 || snapshot.unsupportedCount > 0) {
      legacyPreviewError.value = `Impor ditahan: ${snapshot.evidenceCount} antre bukti pembayaran dan ${snapshot.unsupportedCount} data yatim/entitas tak didukung perlu ditangani sebelum impor.`
      return
    }
    if (snapshot.total === 0) {
      legacyPreviewError.value = 'Tidak ada data bisnis pada perangkat ini. Untuk perangkat benar-benar kosong, pilih toko lalu mulai sinkronisasi biasa.'
      return
    }
    await saveLegacyBackup(snapshot)
    legacyBackupSaved.value = true
    const source = {
      user_id: localId(account.previousUserId),
      store_id: localId(account.previousStoreId),
      had_previous_sync: snapshot.hadPreviousSync,
    }
    const prepared: { batch: LegacySnapshotBatch; preview: LegacyImportPreview }[] = []
    for (const batch of snapshot.batches) {
      const preview = await account.api.legacyImportPreview({
        store_id: legacyTargetId.value,
        device_id: useSettingsStore().deviceId,
        source,
        attest_target: true,
        ...(idToken ? { id_token: idToken } : { password: legacyPassword.value }),
        manifest: batch.manifest,
        changes: batch.changes,
      })
      prepared.push({ batch, preview })
      legacyPrepared.value = [...prepared]
      if (!preview.can_commit || !preview.preview_token) break
    }
    if (prepared.length !== snapshot.batches.length) {
      legacyPreviewError.value = 'Sebagian batch belum mendapat pratinjau server. Tidak ada data yang dikirim; periksa konflik lalu coba lagi.'
    } else if (!prepared.every(({ preview }) => preview.can_commit && preview.preview_token)) {
      legacyPreviewError.value = 'Server menemukan konflik atau data yang perlu ditinjau. Belum ada data yang diimpor.'
    }
  } catch (e) {
    legacyPreviewError.value = e instanceof Error ? e.message : String(e)
  } finally {
    legacyPreparing.value = false
  }
}

async function previewLegacyImport() {
  await buildPreview()
}

async function createRecoveryStore() {
  if (!recoveryStoreName.value.trim() || !recoveryStoreAddress.value.trim() || status.value === 'loading') return
  if (await account.createStoreDuringRecovery(recoveryStoreName.value, recoveryStoreAddress.value, recoveryStorePhone.value)) {
    recoveryStoreName.value = ''
    recoveryStoreAddress.value = ''
    recoveryStorePhone.value = ''
    legacyPreviewError.value = 'Toko dibuat. Pilih toko, periksa ringkasan, lalu jalankan impor Owner.'
    legacySnapshot.value = await buildLegacySnapshot({ deviceId: useSettingsStore().deviceId, sourceUserId: account.previousUserId, sourceStoreId: account.previousStoreId })
  }
}

async function previewLegacyImportWithGoogle() {
  legacyPreparing.value = true
  legacyPreviewError.value = ''
  try {
    await buildPreview(await signInWithGoogle())
  } catch (e) {
    legacyPreviewError.value = e instanceof Error ? e.message : String(e)
  } finally {
    legacyPreparing.value = false
  }
}

async function commitLegacyImport(idToken?: string) {
  if (!legacySnapshot.value || !legacyCanCommit.value || !legacyTargetId.value || !legacyAttestTarget.value) return
  if (!idToken && !legacyPassword.value) {
    legacyPreviewError.value = 'Masukkan kembali password Owner atau pilih verifikasi Google untuk mengonfirmasi impor.'
    return
  }
  legacyConfirmOpen.value = false
  legacyCommitting.value = true
  legacyPreviewError.value = ''
  legacyProgress.value = 0
  try {
    const now = Date.now()
    const needsRefresh = legacyPrepared.value.some(({ preview }) => !preview.expires_at || Date.parse(preview.expires_at) - now < 15_000)
    if (needsRefresh) await buildPreview(idToken)
    if (!legacyCanCommit.value) throw new Error('Pratinjau impor berakhir atau tidak lagi valid. Periksa ulang sebelum melanjutkan.')
    for (const { batch, preview } of legacyPrepared.value) {
      if (!preview.preview_token) throw new Error(`Pratinjau batch ${batch.index + 1} tidak memiliki token.`)
      const committed = await account.api.legacyImportCommit({
        preview_token: preview.preview_token,
        confirmation_store_id: legacyTargetId.value,
        device_id: useSettingsStore().deviceId,
        ...(idToken ? { id_token: idToken } : { password: legacyPassword.value }),
        manifest: batch.manifest,
        changes: batch.changes,
      })
      assertPushResultMatchesSubmitted({ acked: committed.acked, rejected: committed.rejected }, batch.changes.map((change) => change.id))
      await acknowledgeLegacyImport(batch, committed.acked)
      legacyProgress.value = batch.index + 1
      if (committed.rejected.length) throw new Error(`Batch ${batch.index + 1} ditolak. Data yang sudah ACK tetap aman; periksa alasan penolakan lalu ulangi.`)
      if (batch.index === legacyPrepared.value.length - 1 && committed.snapshot_complete !== true) {
        throw new Error('Server belum mengonfirmasi seluruh snapshot. Data lokal dipertahankan; jangan pilih toko lain sebelum pemeriksaan selesai.')
      }
    }
    if (!(await account.completeLegacyImport(legacyTargetId.value))) throw new Error(account.error ?? 'Gagal mengaktifkan toko tujuan setelah impor.')
    legacyPassword.value = ''
    await sync.start()
    await sync.syncNow()
    await router.replace('/')
  } catch (e) {
    legacyPreviewError.value = e instanceof Error ? e.message : String(e)
  } finally {
    legacyCommitting.value = false
  }
}

async function commitLegacyImportWithGoogle() {
  legacyPreviewError.value = ''
  try { await commitLegacyImport(await signInWithGoogle()) }
  catch (e) { legacyPreviewError.value = e instanceof Error ? e.message : String(e) }
}

onMounted(async () => {
  await sync.refreshPending()
  if (account.isOnboardingPending) {
    await router.replace('/onboarding')
    return
  }
  if (account.storeSelectionRequired && !account.isRecoveryRequired) {
    await router.replace('/stores/select')
    return
  }
  if (account.isRecoveryRequired) {
    if (!stores.value.length) await account.refreshStores()
    try {
      legacySnapshot.value = await buildLegacySnapshot({ deviceId: useSettingsStore().deviceId, sourceUserId: account.previousUserId, sourceStoreId: account.previousStoreId })
    } catch (e) {
      legacyPreviewError.value = e instanceof Error ? e.message : String(e)
    }
  }
})

function switchMode(m: 'login' | 'register') {
  if (m === 'register' && !publicRegistrationEnabled) return
  mode.value = m
  localError.value = ''
  account.error = null
}

async function onSubmit() {
  localError.value = ''
  if (mode.value === 'register' && !publicRegistrationEnabled) return
  let ok = false
  if (mode.value === 'register') {
    if (!name.value.trim()) {
      localError.value = 'Nama wajib diisi.'
      return
    }
    if (password.value !== password2.value) {
      localError.value = 'Konfirmasi kata sandi tidak cocok.'
      return
    }
    ok = await account.registerEmail(name.value.trim(), email.value.trim(), password.value)
  } else {
    ok = await account.loginEmail(email.value.trim(), password.value)
  }
  if (ok) {
    password.value = ''
    password2.value = ''
    if (account.isOnboardingPending) {
      await router.replace('/onboarding')
      return
    }
    if (account.isRecoveryRequired) return
    if (account.storeSelectionRequired) {
      await router.replace('/stores/select')
      return
    }
    await sync.start()
    await sync.syncNow()
  }
}

async function onGoogleLogin() {
  if (await account.loginGoogle()) {
    if (account.isOnboardingPending) {
      await router.replace('/onboarding')
      return
    }
    if (account.isRecoveryRequired) return
    if (account.storeSelectionRequired) {
      await router.replace('/stores/select')
      return
    }
    await sync.start()
    await sync.syncNow()
  }
}

// Ganti outlet = destruktif (data lokal outlet lama di-reset) → wajib konfirmasi.
const pendingSwitch = ref<{ id: string; name: string } | null>(null)
const switching = ref(false)
const outletTransitionError = ref('')

function askSwitch(s: { id: string | number; name: string }) {
  outletTransitionError.value = ''
  pendingSwitch.value = { id: String(s.id), name: s.name }
}

async function prepareOutletTransition(): Promise<boolean> {
  outletTransitionError.value = ''
  await sync.syncNow()
  await sync.refreshPending()

  if (evidencePending.value > 0) {
    outletTransitionError.value =
      'Bukti pembayaran belum terkirim. Periksa koneksi lalu sinkronkan kembali sebelum pindah atau menambah outlet.'
    return false
  }

  if (pending.value === 0 && failedCount.value === 0) return true

  outletTransitionError.value =
    failedCount.value > 0
      ? 'Perubahan belum aman disinkronkan. Ada perubahan gagal; gunakan Coba lagi terlebih dahulu sebelum pindah outlet.'
      : 'Perubahan belum aman disinkronkan. Periksa koneksi lalu sinkronkan kembali sebelum pindah outlet.'
  return false
}

async function confirmSwitch() {
  const target = pendingSwitch.value
  if (!target || switching.value) return
  switching.value = true
  try {
    if (!(await prepareOutletTransition())) return
    if (!(await account.setCurrentStore(target.id))) {
      outletTransitionError.value = account.error ?? outletTransitionError.value
      return
    }
    pendingSwitch.value = null
    await sync.syncNow()
  } finally {
    switching.value = false
  }
}

// --- Kelola outlet ---
const showAddStore = ref(false)
const newStoreName = ref('')
const newStoreAddress = ref('')
const newStorePhone = ref('')
const recoveryStoreName = ref('')
const recoveryStoreAddress = ref('')
const recoveryStorePhone = ref('')
const editingId = ref<string | null>(null)
const editName = ref('')

async function onAddStore() {
  if (!canCreateStore.value) return
  const storeName = newStoreName.value.trim()
  const storeAddress = newStoreAddress.value.trim()
  if (!storeName || !storeAddress || switching.value) return
  switching.value = true
  try {
    if (!(await prepareOutletTransition())) return
    if (!(await account.createStore(storeName, storeAddress, newStorePhone.value.trim()))) {
      outletTransitionError.value = account.error ?? outletTransitionError.value
      return
    }
    newStoreName.value = ''
    newStoreAddress.value = ''
    newStorePhone.value = ''
    showAddStore.value = false
    await router.replace('/stores/select')
  } finally {
    switching.value = false
  }
}

function startRename(s: { id: string | number; name: string }) {
  editingId.value = String(s.id)
  editName.value = s.name
}

async function onRename(s: { id: string | number }) {
  if (!editName.value.trim()) return
  if (await account.renameStore(s.id, editName.value.trim())) editingId.value = null
}

const syncLabel = computed(() => {
  if (failedCount.value > 0) return 'Perlu perhatian'

  switch (syncStatus.value) {
    case 'syncing':
      return 'Menyinkronkan…'
    case 'idle':
      return 'Tersinkron'
    case 'offline':
      return 'Offline'
    case 'error':
      return 'Gagal sync'
    default:
      return 'Nonaktif'
  }
})

</script>

<template>
  <div class="min-h-screen bg-background pb-10">
    <AppHeader :title="isAuthenticated ? 'Akun & Outlet' : 'Masuk ke POSIR'" :subtitle="isAuthenticated ? 'Kelola outlet dan sinkronisasi akun' : 'Daftar atau login sebelum memakai kasir'" :back="isAuthenticated" />
    <div class="space-y-5 p-4">
      <section v-if="!isAuthenticated && unsentChanges > 0" class="space-y-3 rounded-2xl border border-amber-500/40 bg-amber-500/10 p-4" role="status" aria-label="Pemulihan data POS lokal">
        <div class="flex items-start gap-3">
          <ShieldAlert class="mt-0.5 size-5 shrink-0 text-amber-700" aria-hidden="true" />
          <div class="space-y-1">
            <h2 class="text-sm font-semibold text-foreground">Ada data lokal belum terkirim</h2>
            <p class="text-xs leading-relaxed text-muted-foreground">Data transaksi tetap tersimpan di perangkat ini. Masuk kembali memakai akun dan toko asal; sinkronisasi baru dapat berjalan setelah berhasil masuk.</p>
          </div>
        </div>
        <p v-if="account.previousStoreId" class="text-xs text-muted-foreground">Toko asal perangkat: ID {{ account.previousStoreId }}.</p>
        <p class="text-xs text-foreground">{{ pending }} perubahan antre · {{ failedCount }} perubahan gagal · {{ evidencePending }} bukti pembayaran antre.</p>
        <p v-if="failedCount > 0" class="text-xs text-amber-900">{{ failedCount }} perubahan pernah gagal. Setelah masuk dengan akun asal, periksa kesalahannya lalu gunakan Coba lagi.</p>
        <p class="text-xs leading-relaxed text-muted-foreground">Jangan hapus data aplikasi atau masuk dengan akun/toko lain untuk mengirim antrean lama. Jika akun atau toko asal sudah tidak tersedia, hubungi pengelola toko sebelum berpindah akun.</p>
      </section>
      <p v-else-if="!isAuthenticated" class="rounded-xl border border-border bg-card p-4 text-sm leading-relaxed text-muted-foreground">Sudah pernah memakai POS tanpa akun? Data di perangkat tidak dihapus saat akun Owner pertama kali ditautkan. Sambungkan internet untuk masuk atau mendaftar.</p>
      <ConnectAuthCard
        v-if="!isAuthenticated"
        :mode="mode" :name="name" :email="email" :password="password" :password2="password2"
        :loading="status === 'loading'" :status="status" :local-error="localError"
        :account-error="error" :has-google="hasGoogle" :public-registration-enabled="publicRegistrationEnabled"
        @update:mode="switchMode" @update:name="name = $event" @update:email="email = $event"
        @update:password="password = $event" @update:password2="password2 = $event"
        @submit="onSubmit" @google-login="onGoogleLogin"
      />
      <template v-else>
        <p v-if="error" class="flex items-start gap-1.5 text-xs text-destructive" role="alert"><AlertCircle class="mt-0.5 size-3.5 shrink-0" /> {{ error }}</p>
        <Card class="border-primary/30 bg-primary/5">
          <CardContent class="space-y-1 p-4">
            <div class="flex items-center gap-2"><Check class="size-4 text-success" /><p class="text-sm font-semibold">{{ user?.name }}</p></div>
            <p class="text-xs text-muted-foreground">{{ user?.email }}</p>
          </CardContent>
        </Card>
        <section v-if="account.isRecoveryRequired" class="space-y-3 rounded-2xl border border-amber-500/40 bg-amber-500/10 p-4" role="alert" aria-label="Pemulihan data POS lokal">
          <div class="flex items-start gap-3">
            <ShieldAlert class="mt-0.5 size-5 shrink-0 text-amber-700" aria-hidden="true" />
            <div class="space-y-1">
              <h2 class="text-sm font-semibold text-foreground">Akun masuk, data lama masih dilindungi</h2>
              <p class="text-xs leading-relaxed text-muted-foreground">{{ recoveryDescription }}</p>
            </div>
          </div>
          <p v-if="unsentChanges > 0" class="text-xs text-foreground">{{ pending }} perubahan antre · {{ failedCount }} perubahan gagal · {{ evidencePending }} bukti pembayaran antre.</p>
          <p v-if="account.previousStoreId || account.previousUserId" class="text-xs text-muted-foreground">Asal data: <span v-if="account.previousStoreId">toko ID {{ account.previousStoreId }}</span><span v-if="account.previousStoreId && account.previousUserId"> · </span><span v-if="account.previousUserId">akun ID {{ account.previousUserId }}</span>.</p>
          <p class="text-xs leading-relaxed text-muted-foreground">Sinkronisasi biasa ditahan. Jangan hapus aplikasi atau data. Pemindahan hanya lewat pratinjau, konfirmasi Owner, dan endpoint impor khusus; data lokal tetap disimpan.</p>
          <div v-if="legacyTargetStores.length" class="space-y-4 rounded-xl border border-amber-600/30 bg-background p-4">
            <div class="flex items-start gap-3">
              <DatabaseBackup class="mt-0.5 size-5 shrink-0 text-primary" aria-hidden="true" />
              <div class="space-y-1"><h3 class="text-sm font-semibold">Impor data perangkat ke toko</h3><p class="text-xs leading-relaxed text-muted-foreground">Ringkasan mencakup seluruh data aktif perangkat, bukan hanya antrean. Tidak ada data yang dihapus dari perangkat atau ditimpa di server. Jika ID bertabrakan atau bukti pembayaran belum ditangani, impor berhenti.</p></div>
            </div>
            <div class="space-y-1.5">
              <Label for="legacy-target-store">Pilih toko tujuan *</Label>
              <select id="legacy-target-store" v-model="legacyTargetId" class="min-h-12 w-full rounded-lg border border-input bg-background px-3 text-base text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring">
                <option value="" disabled>Pilih toko Owner</option>
                <option v-for="store in legacyTargetStores" :key="String(store.id)" :value="String(store.id)">{{ store.name }}</option>
              </select>
            </div>
            <div v-if="legacySnapshot" class="space-y-2 rounded-lg bg-muted/50 p-3" aria-label="Ringkasan data lokal">
              <div class="flex justify-between text-sm font-semibold"><span>Total baris data</span><span>{{ legacySnapshot.total }}</span></div>
              <div class="grid grid-cols-2 gap-x-3 gap-y-1 text-xs text-muted-foreground sm:grid-cols-4">
                <div v-for="(count, entity) in legacySnapshot.counts" :key="entity" class="flex justify-between gap-2"><span>{{ entity }}</span><span class="font-medium text-foreground">{{ count }}</span></div>
              </div>
            <p class="text-xs" :class="legacySnapshot.evidenceCount || legacySnapshot.unsupportedCount ? 'text-destructive' : 'text-muted-foreground'">{{ legacySnapshot.evidenceCount }} antre bukti pembayaran · {{ legacySnapshot.unsupportedCount }} antrean yatim/entitas tak didukung.</p>
              <p v-if="legacyBackupSaved" class="text-xs text-success">Cadangan lokal privat tersimpan di area aplikasi sebelum pratinjau.</p>
            </div>
            <div class="space-y-1.5">
              <Label for="legacy-owner-password">Password Owner</Label>
              <Input id="legacy-owner-password" v-model="legacyPassword" class="min-h-12 text-base" type="password" autocomplete="current-password" placeholder="Masukkan ulang untuk verifikasi" />
              <p class="text-xs text-muted-foreground">Password hanya dikirim untuk verifikasi backend dan tidak disimpan.</p>
            </div>
            <label class="flex min-h-12 items-start gap-3 rounded-lg border border-border p-3 text-sm leading-relaxed">
              <input v-model="legacyAttestTarget" type="checkbox" class="mt-1 size-4 shrink-0 accent-primary" />
              <span>Saya memastikan data lokal perangkat ini memang milik toko tujuan yang saya pilih.</span>
            </label>
            <div class="grid gap-2 sm:grid-cols-2">
              <Button class="min-h-12" :disabled="legacyPreparing || legacyCommitting || !legacyPassword || !legacyTargetId || !legacyAttestTarget" @click="previewLegacyImport"><Loader2 v-if="legacyPreparing" class="size-4 animate-spin" /> Periksa & siapkan impor</Button>
              <Button v-if="hasGoogle" variant="outline" class="min-h-12" :disabled="legacyPreparing || legacyCommitting || !legacyTargetId || !legacyAttestTarget" @click="previewLegacyImportWithGoogle">Verifikasi Google & pratinjau</Button>
            </div>
            <p v-if="legacyPreviewError" class="rounded-lg border border-destructive/40 bg-destructive/10 p-3 text-sm text-destructive" role="alert">{{ legacyPreviewError }}</p>
            <div v-if="legacyPrepared.length" class="space-y-3 rounded-lg border border-border p-3">
              <div class="flex items-center justify-between gap-2"><p class="text-sm font-semibold">Hasil pratinjau server</p><Badge :variant="legacyCanCommit ? 'secondary' : 'destructive'">{{ legacyCanCommit ? 'Siap diimpor' : 'Ditahan' }}</Badge></div>
              <div v-for="item in legacyPrepared" :key="item.batch.index" class="space-y-1 border-t border-border pt-2 text-xs">
                <p class="font-medium">Batch {{ item.batch.index + 1 }} · {{ item.preview.store.name }} · {{ item.preview.counts.total }} baris · {{ item.preview.provenance === 'owner_attested' ? 'dikonfirmasi Owner' : 'asal cocok' }}</p>
                <p v-if="item.preview.identical?.length || (item.preview.counts.already_imported ?? 0) > 0" class="text-success">
                  {{ item.preview.counts.already_imported ?? item.preview.identical?.length }} baris identik sudah ada di toko tujuan dan akan dilewati tanpa ditimpa.
                </p>
                <template v-if="item.preview.conflicts.length">
                  <p class="text-destructive">
                    {{ item.preview.conflicts.length }} baris memakai ID yang sudah ada di toko tujuan. Batch ditahan agar data server tidak tertimpa; data perangkat juga tetap utuh.
                  </p>
                  <ul class="space-y-1 rounded-md bg-destructive/5 p-2 text-muted-foreground" aria-label="Contoh ID yang bentrok">
                    <li v-for="conflict in item.preview.conflicts.slice(0, 5)" :key="`${conflict.entity}:${conflict.id}`" class="break-all">
                      {{ conflict.entity.replaceAll('_', ' ') }} · {{ conflict.id }}
                    </li>
                  </ul>
                  <p v-if="item.preview.conflicts.length > 5" class="text-muted-foreground">
                    Dan {{ item.preview.conflicts.length - 5 }} ID lain. Jangan hapus atau reset data; Owner perlu meninjau ID yang sudah ada sebelum impor dicoba lagi.
                  </p>
                  <p v-else class="text-muted-foreground">Jangan hapus atau reset data; Owner perlu meninjau ID yang sudah ada sebelum impor dicoba lagi.</p>
                </template>
                <p v-if="item.preview.blocked.length" class="text-destructive">{{ item.preview.blocked.length }} baris diblokir. Periksa alasan melalui dukungan.</p>
              </div>
              <p v-if="legacyCanCommit" class="text-xs leading-relaxed text-muted-foreground">Pratinjau berlaku 5 menit. Konfirmasi berikutnya akan mengimpor per batch. Jika koneksi terputus, batch yang sudah di-ACK tidak diulang sebagai transaksi baru.</p>
              <Button class="min-h-12 w-full" :disabled="!legacyCanCommit || legacyCommitting" @click="legacyConfirmOpen = true">Tinjau konfirmasi impor</Button>
              <p v-if="legacyCommitting" class="text-xs text-muted-foreground" role="status">Memproses batch {{ legacyProgress }} dari {{ legacyPrepared.length }}… Data lokal tetap utuh.</p>
            </div>
          </div>
          <div v-else class="space-y-3 rounded-xl border border-border bg-background p-4">
            <h3 class="text-sm font-semibold">Belum ada toko Owner</h3>
            <p class="text-xs leading-relaxed text-muted-foreground">Lengkapi setup akun Owner dahulu. Jika setup sudah selesai tetapi belum memiliki toko, buat toko tujuan di sini tanpa mengubah data lokal.</p>
            <div class="space-y-1"><Label for="recovery-store-name">Nama toko *</Label><Input id="recovery-store-name" v-model="recoveryStoreName" class="min-h-12 text-base" autocomplete="organization" /></div>
            <div class="space-y-1"><Label for="recovery-store-address">Alamat toko *</Label><textarea id="recovery-store-address" v-model="recoveryStoreAddress" rows="3" class="min-h-12 w-full rounded-lg border border-input bg-background p-3 text-base text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring" /></div>
            <div class="space-y-1"><Label for="recovery-store-phone">Telepon toko</Label><Input id="recovery-store-phone" v-model="recoveryStorePhone" class="min-h-12 text-base" type="tel" inputmode="tel" /></div>
            <Button class="min-h-12 w-full" :disabled="status === 'loading' || !recoveryStoreName.trim() || !recoveryStoreAddress.trim()" @click="createRecoveryStore">Buat toko untuk pemulihan</Button>
          </div>
        <BottomSheet :open="legacyConfirmOpen" title="Konfirmasi pemindahan data" @update:open="(v: boolean) => { if (!legacyCommitting) legacyConfirmOpen = v }">
          <div class="space-y-4 p-5">
            <p class="text-sm leading-relaxed text-muted-foreground">Impor {{ legacySnapshot?.total ?? 0 }} baris ke <span class="font-semibold text-foreground">{{ legacyTargetStores.find((store) => String(store.id) === legacyTargetId)?.name }}</span>? Server sudah memeriksa konflik. Data perangkat tidak dihapus.</p>
            <div class="space-y-2">
              <Label for="legacy-confirm-password">Verifikasi ulang password Owner</Label>
              <Input id="legacy-confirm-password" v-model="legacyPassword" class="min-h-12 text-base" type="password" autocomplete="current-password" placeholder="Password Owner" />
              <Button v-if="hasGoogle" variant="outline" class="min-h-12 w-full" :disabled="legacyCommitting" @click="commitLegacyImportWithGoogle">Konfirmasi dengan Google</Button>
            </div>
            <div class="flex gap-2">
              <Button variant="outline" class="min-h-12 flex-1" :disabled="legacyCommitting" @click="legacyConfirmOpen = false">Batal</Button>
              <Button class="min-h-12 flex-1" :disabled="legacyCommitting || !legacyPassword" @click="commitLegacyImport()"><Loader2 v-if="legacyCommitting" class="size-4 animate-spin" /> {{ legacyCommitting ? 'Mengimpor…' : 'Konfirmasi & impor' }}</Button>
            </div>
          </div>
        </BottomSheet>
        </section>
        <template v-else>
        <section v-if="stores.length" class="space-y-2">
          <div class="flex items-center justify-between">
            <Label>Outlet</Label>
            <Button v-if="canCreateStore" variant="ghost" size="sm" class="h-7 gap-1 text-primary" @click="showAddStore = !showAddStore"><Plus class="size-4" /> Tambah</Button>
          </div>
          <div v-if="showAddStore && canCreateStore" class="space-y-3 rounded-xl border border-border p-4">
            <div class="space-y-1"><Label for="new-store-name">Nama toko *</Label><Input id="new-store-name" v-model="newStoreName" class="min-h-12 text-base" autocomplete="organization" placeholder="Nama toko / cabang" /></div>
            <div class="space-y-1"><Label for="new-store-address">Alamat toko *</Label><textarea id="new-store-address" v-model="newStoreAddress" rows="3" autocomplete="street-address" class="min-h-12 w-full rounded-lg border border-input bg-background p-3 text-base text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring" /></div>
            <div class="space-y-1"><Label for="new-store-phone">Telepon toko</Label><Input id="new-store-phone" v-model="newStorePhone" class="min-h-12 text-base" type="tel" inputmode="tel" placeholder="08…" /></div>
            <p class="text-xs text-muted-foreground">Profil pemilik dan nama usaha tetap mengikuti akun Owner. Toko baru memiliki alamat serta telepon sendiri.</p>
            <Button class="min-h-12 w-full" :disabled="status === 'loading' || switching || !newStoreName.trim() || !newStoreAddress.trim()" @click="onAddStore">Simpan dan pilih toko</Button>
          </div>
          <p v-if="outletTransitionError" class="flex items-start gap-1.5 text-xs text-destructive" role="alert"><AlertCircle class="mt-0.5 size-3.5 shrink-0" /> {{ outletTransitionError }}</p>
          <div class="space-y-2">
            <div v-for="s in stores" :key="String(s.id)" class="flex items-center gap-2 rounded-lg border p-3 text-sm" :class="String(s.id) === currentStoreId ? 'border-primary bg-primary/10' : 'border-border'">
              <template v-if="editingId === String(s.id)">
                <Input v-model="editName" class="h-8 flex-1" @keyup.enter="onRename(s)" />
                <Button size="sm" class="h-8" @click="onRename(s)">OK</Button>
                <Button size="sm" variant="ghost" class="h-8" @click="editingId = null">Batal</Button>
              </template>
              <template v-else>
                <div class="flex min-w-0 flex-1 items-center gap-2">
                  <span class="truncate font-medium">{{ s.name }}</span><Badge variant="secondary">{{ s.role }}</Badge>
                  <Badge v-if="String(s.id) === currentStoreId" class="bg-primary/15 text-primary hover:bg-primary/15">Aktif</Badge>
                </div>
                <Button v-if="String(s.id) !== currentStoreId" size="sm" variant="outline" class="h-8" @click="askSwitch(s)">Ganti</Button>
                <button v-if="s.role === 'owner'" class="text-muted-foreground transition active:text-foreground" aria-label="Ganti nama outlet" @click="startRename(s)"><Pencil class="size-4" /></button>
              </template>
            </div>
          </div>
        </section>
        <BottomSheet :open="!!pendingSwitch" title="Ganti outlet?" @update:open="(v: boolean) => { if (!v && !switching) pendingSwitch = null }">
          <div class="space-y-4 p-5">
            <p class="text-sm text-muted-foreground">Pindah ke <span class="font-semibold text-foreground">{{ pendingSwitch?.name }}</span>? Data outlet saat ini akan dibersihkan dari perangkat lalu diganti data outlet tujuan. Perubahan yang belum tersinkron dikirim dulu — data di server tetap aman.</p>
            <p v-if="outletTransitionError" class="flex items-start gap-1.5 text-xs text-destructive" role="alert"><AlertCircle class="mt-0.5 size-3.5 shrink-0" /> {{ outletTransitionError }}</p>
            <div class="flex gap-2">
              <Button variant="outline" class="flex-1" :disabled="switching" @click="pendingSwitch = null">Batal</Button>
              <Button class="flex-1" :disabled="switching" @click="confirmSwitch"><Loader2 v-if="switching" class="size-4 animate-spin" /> Ya, ganti</Button>
            </div>
          </div>
        </BottomSheet>
        <SyncStatusCard
          :sync-status="syncStatus" :sync-label="syncLabel" :pending="pending" :last-error="lastError"
          :last-synced-at="lastSyncedAt" :failed-changes="failedChanges" :failed-count="failedCount"
          @sync="sync.syncNow()" @retry="sync.retryFailed()"
        />
        </template>
        <AccountLogoutAction />
      </template>
    </div>
  </div>
</template>
