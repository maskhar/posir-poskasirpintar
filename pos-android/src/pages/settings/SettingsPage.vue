<script setup lang="ts">
import { computed, ref, onMounted, watch } from 'vue'
import { useRouter } from 'vue-router'
import { storeToRefs } from 'pinia'
import { App as CapacitorApp } from '@capacitor/app'
import { Capacitor } from '@capacitor/core'
import AppHeader from '@/components/layout/AppHeader.vue'
import { Card, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Switch } from '@/components/ui/switch'
import { Badge } from '@/components/ui/badge'
import BottomSheet from '@/components/common/BottomSheet.vue'
import PinPad from '@/components/common/PinPad.vue'
import AccountLogoutAction from '@/components/settings/AccountLogoutAction.vue'
import {
  Store, Lock, Moon, Cloud, Smartphone, Save, ImagePlus, Sparkles, Check,
  ArrowLeftRight, UserRound,
  QrCode, Loader2, KeyRound, LockKeyhole,
} from 'lucide-vue-next'
import { useSettingsStore, type SplashBg } from '@/stores/settings'
import { useMediaStore } from '@/stores/media'
import { useAuthStore } from '@/stores/auth'
import { useAccountStore } from '@/stores/account'
import { pickImage, downscale } from '@/lib/image'
import { decodeQrFromDataUrl, encodeQrToDataUrl, isValidQris } from '@/lib/qris'

const settings = useSettingsStore()
const media = useMediaStore()
const auth = useAuthStore()
const account = useAccountStore()
const router = useRouter()
const appVersion = ref(__APP_VERSION__)
const { storeName, storeOwner, storeLogo, storeLogoUrl, storeLogoConfigured, loginEnabled, hasPin, theme, devicePrefix,
  splashEnabled, splashBg, qrisPayload, qrisDynamic } = storeToRefs(settings)

const name = ref(storeName.value)
const owner = ref(storeOwner.value)
const savingProfile = ref(false)
const savedFlash = ref(false)
const profileError = ref('')
const profileLoadFailed = ref(false)
const profileLoading = ref(false)
const profileLoadedStoreId = ref<string | null>(null)
const logoDirty = ref(false)
const removeLogoRequested = ref(false)
let profileLoadRequest = 0
const logoBusy = ref(false)
const qrisBusy = ref(false)
const qrisError = ref('')
const qrisPreview = ref<string | null>(null)
const canEditProfile = computed(() => !account.isAuthenticated || account.currentStore?.role === 'owner')
const profileReady = computed(() => !account.isAuthenticated || profileLoadedStoreId.value === account.currentStoreId)
const profileLogoSrc = computed(() => {
  if (removeLogoRequested.value) return null
  if (logoDirty.value) return media.url(storeLogo.value)
  if (storeLogoConfigured.value) return storeLogoUrl.value ? media.url(storeLogoUrl.value) : null
  return media.url(storeLogo.value)
})

const SPLASH_BGS: Array<{ id: SplashBg; label: string; swatch: string }> = [
  { id: 'brand', label: 'Brand', swatch: 'bg-gradient-to-b from-hero to-hero/80' },
  { id: 'light', label: 'Terang', swatch: 'bg-background border border-border' },
  { id: 'dark', label: 'Gelap', swatch: 'bg-slate-900' },
]

onMounted(async () => {
  if (Capacitor.isNativePlatform()) {
    void CapacitorApp.getInfo().then((info) => {
      if (info.version) appVersion.value = info.version
    }).catch(() => { /* The package version remains as a safe fallback. */ })
  }

  name.value = storeName.value
  owner.value = storeOwner.value
  if (storeLogo.value) media.ensure([storeLogo.value])
  const storeId = account.currentStoreId
  const scopeVersion = settings.storeScopeVersion
  if (account.isAuthenticated && storeId) {
    try {
      const cloud = await account.api.posSettings(storeId)
      if (String(cloud.store_id) === storeId && sameStoreScope(storeId, scopeVersion)) {
        await settings.applyCloudQris(cloud.qris_payload, scopeVersion)
        await settings.applyCloudReceipt(cloud.receipt_settings, scopeVersion)
        await settings.applyCloudReceiptLogo(cloud.receipt_logo_url, scopeVersion)
        await settings.applyCloudCheckout(cloud.checkout_settings, cloud.active_vouchers, scopeVersion)
      }
    } catch { /* Cached outlet QRIS remains available if cloud settings cannot load. */ }
  }
  await renderQrisPreview()
})

watch(storeLogo, (logo) => {
  if (logo) void media.ensure([logo])
}, { immediate: true })

watch(
  () => [account.isAuthenticated, account.currentStoreId, settings.storeScopeVersion] as const,
  ([authenticated, storeId]) => {
    profileLoadedStoreId.value = null
    if (authenticated && storeId) void loadCloudStoreProfile(storeId)
  },
  { immediate: true },
)

function currentProfileScope(storeId: string, scopeVersion: number, userId: string) {
  return account.isAuthenticated
    && account.currentStoreId === storeId
    && String(account.user?.id ?? '') === userId
    && settings.storeScopeVersion === scopeVersion
}

async function loadCloudStoreProfile(storeId: string) {
  const request = ++profileLoadRequest
  const scopeVersion = settings.storeScopeVersion
  const userId = String(account.user?.id ?? '')
  if (!userId) return
  profileLoading.value = true
  profileError.value = ''
  profileLoadFailed.value = false
  try {
    let profile = await account.api.storeProfile(storeId)
    if (request !== profileLoadRequest || !currentProfileScope(storeId, scopeVersion, userId)) return
    if (String(profile.store_id) !== storeId) throw new Error('Profil berasal dari outlet yang berbeda.')
    if (!(await settings.applyCloudStoreProfile(profile, scopeVersion))) return
    profileLoadedStoreId.value = storeId
    name.value = profile.name
    owner.value = profile.owner_name ?? ''

    // One-time migration: import only the legacy logo, never local name/owner.
    // The server tombstone prevents a removed logo from being resurrected.
    if (!profile.logo_configured && !profile.logo_url && account.currentStore?.role === 'owner' && storeLogo.value) {
      const localLogo = await media.blob(storeLogo.value)
      if (localLogo && request === profileLoadRequest && currentProfileScope(storeId, scopeVersion, userId)) {
        profile = await account.api.updateStoreProfile({
          name: profile.name,
          owner_name: profile.owner_name ?? '',
          logo: localLogo,
          filename: 'store-logo.png',
        }, storeId)
        if (request !== profileLoadRequest || !currentProfileScope(storeId, scopeVersion, userId)) return
        if (String(profile.store_id) !== storeId) throw new Error('Unggahan logo berasal dari outlet yang berbeda.')
        await settings.applyCloudStoreProfile(profile, scopeVersion)
      }
    }
  } catch (error) {
    if (request === profileLoadRequest && currentProfileScope(storeId, scopeVersion, userId)) {
      profileLoadFailed.value = true
      profileError.value = error instanceof Error ? error.message : 'Profil outlet belum tersinkron. Data lokal tetap digunakan.'
    }
  } finally {
    if (request === profileLoadRequest) profileLoading.value = false
  }
}

function retryLoadProfile() {
  if (account.currentStoreId) void loadCloudStoreProfile(account.currentStoreId)
}

function sameStoreScope(storeId: string, scopeVersion: number) {
  return account.currentStoreId === storeId && settings.storeScopeVersion === scopeVersion
}

async function renderQrisPreview() {
  const payload = qrisPayload.value
  const storeId = account.currentStoreId
  const scopeVersion = settings.storeScopeVersion
  try {
    const preview = payload ? await encodeQrToDataUrl(payload) : null
    if (account.currentStoreId === storeId && settings.storeScopeVersion === scopeVersion) qrisPreview.value = preview
  } catch {
    if (account.currentStoreId === storeId && settings.storeScopeVersion === scopeVersion) {
      qrisPreview.value = null
      qrisError.value = 'QRIS outlet tidak dapat ditampilkan. Unggah ulang gambar QRIS yang valid.'
    }
  }
}

watch(() => account.currentStoreId, () => {
  qrisError.value = ''
  void renderQrisPreview()
})

async function chooseQris() {
  const authenticated = account.isAuthenticated
  const storeId = account.currentStoreId
  const scopeVersion = settings.storeScopeVersion
  qrisError.value = ''
  try {
    const dataUrl = await pickImage()
    if (!dataUrl) return
    qrisBusy.value = true
    const payload = await decodeQrFromDataUrl(dataUrl)
    if (!payload) {
      qrisError.value = 'QR tidak terbaca. Coba gambar QRIS yang lebih jelas/besar.'
      return
    }
    if (!isValidQris(payload)) {
      qrisError.value = 'Gambar ini sepertinya bukan QRIS statis yang valid.'
      return
    }
    if (account.isAuthenticated !== authenticated) {
      qrisError.value = 'Akun berubah saat memilih QRIS. Silakan buka ulang pengaturan.'
      return
    }
    if (authenticated) {
      if (!storeId || !sameStoreScope(storeId, scopeVersion)) {
        qrisError.value = 'Outlet berubah saat memilih QRIS. Buka ulang pengaturan outlet.'
        return
      }
      if (account.currentStore?.role !== 'owner') {
        qrisError.value = 'Hanya Owner yang dapat mengubah QRIS outlet.'
        return
      }
      const image = await fetch(dataUrl).then((response) => response.blob())
      if (!sameStoreScope(storeId, scopeVersion)) {
        qrisError.value = 'Outlet berubah saat memilih QRIS. Coba lagi pada outlet tujuan.'
        return
      }
      const uploaded = await account.api.uploadStoreQris({ payload, image, filename: `qris-${storeId}.png` }, storeId)
      if (!sameStoreScope(storeId, scopeVersion)) return
      if (String(uploaded.store_id) !== storeId) throw new Error('Respons QRIS berasal dari outlet yang berbeda. Muat ulang halaman.')
      if (!(await settings.applyCloudQris(uploaded.qris_payload, scopeVersion))) return
    } else {
      await settings.setQris(payload)
    }
    await renderQrisPreview()
  } catch (e) {
    qrisError.value = e instanceof Error ? e.message : 'Gagal mengunggah QRIS outlet. Coba lagi saat koneksi stabil.'
  } finally {
    qrisBusy.value = false
  }
}

async function removeQris() {
  const storeId = account.currentStoreId
  const scopeVersion = settings.storeScopeVersion
  if (account.isAuthenticated) {
    if (!storeId || !sameStoreScope(storeId, scopeVersion)) {
      qrisError.value = 'Outlet berubah. Buka ulang pengaturan QRIS.'
      return
    }
    if (account.currentStore?.role !== 'owner') {
      qrisError.value = 'Hanya Owner yang dapat mengubah QRIS outlet.'
      return
    }
    qrisBusy.value = true
    try {
      const uploaded = await account.api.uploadStoreQris({ payload: null, removeImage: true }, storeId)
      if (String(uploaded.store_id) !== storeId) throw new Error('Respons QRIS berasal dari outlet yang berbeda.')
    }
    catch (e) { qrisError.value = e instanceof Error ? e.message : 'QRIS tidak berhasil dihapus dari server.'; qrisBusy.value = false; return }
    finally { qrisBusy.value = false }
    if (!sameStoreScope(storeId, scopeVersion)) return
  }
  if (!(await settings.applyCloudQris(null, account.isAuthenticated ? scopeVersion : undefined))) return
  qrisPreview.value = null
  qrisError.value = ''
}

async function chooseLogo() {
  const dataUrl = await pickImage()
  if (!dataUrl) return
  if (account.isAuthenticated && account.currentStore?.role !== 'owner') {
    profileError.value = 'Hanya Owner yang dapat mengubah profil outlet.'
    return
  }
  logoBusy.value = true
  try {
    // PNG biar transparansi logo kejaga; ukuran kecil (256px).
    const img = await downscale(dataUrl, { maxDim: 256, mime: 'image/png' })
    const ref_ = await media.save(img)
    await settings.setLogo(ref_)
    removeLogoRequested.value = false
    if (account.isAuthenticated) {
      logoDirty.value = true
      await saveProfile()
    }
  } finally {
    logoBusy.value = false
  }
}

async function removeLogo() {
  if (account.isAuthenticated) {
    if (account.currentStore?.role !== 'owner') return
    removeLogoRequested.value = true
    await saveProfile()
    return
  }
  await settings.setLogo(null)
}

async function saveProfile() {
  profileError.value = ''
  profileLoadFailed.value = false
  savingProfile.value = true
  const nextName = name.value.trim() || 'POSIR'
  const nextOwner = owner.value.trim()
  try {
    if (account.isAuthenticated) {
      const storeId = account.currentStoreId
      const scopeVersion = settings.storeScopeVersion
      const userId = String(account.user?.id ?? '')
      if (!storeId || !userId) throw new Error('Pilih outlet aktif sebelum menyimpan profil.')
      if (account.currentStore?.role !== 'owner') throw new Error('Hanya Owner yang dapat menyimpan profil outlet.')
      if (profileLoadedStoreId.value !== storeId) {
        throw new Error('Profil cloud belum termuat. Coba muat ulang sebelum menyimpan agar data outlet tidak tertimpa data lama perangkat.')
      }
      const logo = logoDirty.value ? await media.blob(storeLogo.value) : null
      if (logoDirty.value && !logo) throw new Error('Logo lokal tidak dapat dibaca. Pilih ulang gambar logo.')
      const profile = await account.api.updateStoreProfile({
        name: nextName,
        owner_name: nextOwner,
        ...(logo ? { logo, filename: 'store-logo.png' } : {}),
        ...(removeLogoRequested.value ? { removeLogo: true } : {}),
      }, storeId)
      if (!currentProfileScope(storeId, scopeVersion, userId)) return
      if (String(profile.store_id) !== storeId) throw new Error('Respons profil berasal dari outlet yang berbeda.')
      if (!(await settings.applyCloudStoreProfile(profile, scopeVersion))) return
      name.value = profile.name
      owner.value = profile.owner_name ?? ''
      logoDirty.value = false
      removeLogoRequested.value = false
      if (profile.logo_configured && !profile.logo_url) await settings.setLogo(null)
    } else {
      await settings.setProfile(nextName, nextOwner)
      if (removeLogoRequested.value) await settings.setLogo(null)
      logoDirty.value = false
      removeLogoRequested.value = false
    }
    savedFlash.value = true
    setTimeout(() => (savedFlash.value = false), 1500)
  } catch (error) {
    profileError.value = error instanceof Error ? error.message : 'Profil belum tersimpan. Periksa koneksi lalu coba lagi.'
  } finally {
    savingProfile.value = false
  }
}

// --- Kunci PIN (Phase 5) ---
const pinSheetOpen = ref(false)
const pinMode = ref<'set' | 'change'>('set') // 'set' = sekalian aktifkan login
const pinStep = ref<'enter' | 'confirm'>('enter')
const pinValue = ref('')
const pinFirst = ref('')
const pinError = ref(false)

const PIN_LEN = 6

function openPinSheet(mode: 'set' | 'change') {
  pinMode.value = mode
  pinStep.value = 'enter'
  pinValue.value = ''
  pinFirst.value = ''
  pinError.value = false
  pinSheetOpen.value = true
}

async function onToggleLogin(v: boolean) {
  if (v) {
    // Nyalakan login butuh PIN dulu — login baru aktif setelah PIN dibuat.
    if (hasPin.value) await settings.setLoginEnabled(true)
    else openPinSheet('set')
  } else {
    await auth.disableLogin() // matikan + bersihkan PIN
  }
}

async function onPinComplete(value: string) {
  if (pinStep.value === 'enter') {
    pinFirst.value = value
    pinValue.value = ''
    pinStep.value = 'confirm'
    return
  }
  // Tahap konfirmasi.
  if (value !== pinFirst.value) {
    pinError.value = true
    setTimeout(() => {
      pinValue.value = ''
      pinFirst.value = ''
      pinStep.value = 'enter'
      pinError.value = false
    }, 600)
    return
  }
  await auth.setPin(value)
  if (pinMode.value === 'set') await auth.enableLogin()
  pinSheetOpen.value = false
}

function lockNow() {
  auth.lock()
  router.push('/lock')
}
</script>

<template>
  <div>
    <AppHeader title="Akun & Setelan" />
    <div class="space-y-5 p-4">
      <!-- Sambungan akun hanya ditawarkan sebelum autentikasi. -->
      <section v-if="!account.isAuthenticated" class="space-y-3">
        <p class="px-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
          Cloud
        </p>
        <Card class="border-primary/30 bg-primary/5">
          <CardContent class="space-y-3 p-4">
            <div class="flex items-center gap-3">
              <div class="flex size-11 items-center justify-center rounded-xl bg-primary/15 text-primary">
                <Cloud class="size-5" />
              </div>
              <div class="flex-1">
                <p class="text-sm font-semibold">POSIR Cloud</p>
                <p class="text-xs text-muted-foreground">
                  Login online, backup & sync data ke cloud
                </p>
              </div>
              <Badge :variant="account.isAuthenticated ? 'success' : 'secondary'">
                {{ account.isAuthenticated ? 'Terhubung' : 'Belum' }}
              </Badge>
            </div>
            <Button variant="outline" class="w-full" @click="router.push('/connect')">
              {{ account.isAuthenticated ? 'Kelola Koneksi' : 'Sambungkan Akun' }}
            </Button>
          </CardContent>
        </Card>
      </section>

      <section v-if="account.isAuthenticated" class="space-y-3">
        <p class="px-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Akun</p>
        <Card>
          <CardContent class="space-y-4 p-4">
            <div class="flex items-start gap-3">
              <div class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary">
                <UserRound class="size-5" aria-hidden="true" />
              </div>
              <div class="min-w-0 flex-1">
                <p class="break-words text-sm font-semibold">{{ account.user?.name || 'Akun POSIR' }}</p>
                <p class="break-words text-xs text-muted-foreground">{{ account.user?.email }}</p>
              </div>
              <Badge variant="success">Terhubung</Badge>
            </div>
            <div class="rounded-xl border border-border bg-muted/30 p-3">
              <p class="text-xs text-muted-foreground">Outlet aktif</p>
              <p class="mt-1 break-words text-sm font-semibold">{{ account.currentStore?.name || 'Belum dipilih' }}</p>
              <p v-if="account.currentStore" class="mt-1 text-xs capitalize text-muted-foreground">Akses {{ account.currentStore.role }}</p>
            </div>
            <div v-if="account.stores.length > 1" class="space-y-2">
              <p class="text-xs leading-relaxed text-muted-foreground">Pindah outlet akan memeriksa sinkronisasi lebih dahulu. Antrean transaksi atau bukti pembayaran yang belum aman akan menahan perpindahan.</p>
              <Button type="button" variant="outline" class="min-h-12 w-full" @click="router.push('/connect')">
                <ArrowLeftRight class="size-4" aria-hidden="true" /> Pindah Outlet
              </Button>
            </div>
            <p v-else class="text-xs leading-relaxed text-muted-foreground">
              Akun ini memiliki satu outlet. Owner dapat menambahkan outlet melalui menu Kelola outlet.
            </p>
          </CardContent>
        </Card>
        <AccountLogoutAction />
      </section>

      <section v-if="['owner', 'superadmin'].includes(account.currentStore?.role ?? '')" class="space-y-3">
        <p class="px-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Outlet</p>
        <Card><CardContent class="flex items-center gap-3 p-4">
          <div class="flex size-10 items-center justify-center rounded-xl bg-muted text-muted-foreground"><Store class="size-5" /></div>
          <div class="min-w-0 flex-1"><p class="text-sm font-medium">Daftar Outlet</p><p class="text-xs text-muted-foreground">Tambah, pilih, dan ubah nama outlet usaha.</p></div>
          <Button variant="outline" class="min-h-11" @click="router.push('/stores/manage')">Kelola</Button>
        </CardContent></Card>
      </section>

      <!-- Profil toko -->
      <section class="space-y-3">
        <p class="px-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
          Profil Toko
        </p>
        <Card>
          <CardContent class="space-y-4 p-4">
            <!-- Logo toko -->
            <div class="flex items-center gap-4">
              <div class="flex size-16 shrink-0 items-center justify-center overflow-hidden rounded-2xl bg-primary/10 text-primary">
                <img
                  v-if="profileLogoSrc"
                  :src="profileLogoSrc"
                  alt="Logo toko"
                  class="size-full object-contain p-1"
                />
                <Store v-else class="size-6" />
              </div>
              <div class="space-y-1.5">
                <p class="text-sm font-medium">Logo Toko</p>
                <p class="text-xs text-muted-foreground">Tampil di home & splash screen.</p>
                <div class="flex items-center gap-2 pt-0.5">
                  <Button v-if="canEditProfile" type="button" variant="outline" size="sm" class="gap-1.5" :disabled="logoBusy || profileLoading || savingProfile" @click="chooseLogo">
                    <ImagePlus class="size-3.5" />
                    {{ profileLogoSrc ? 'Ganti' : 'Tambah' }}
                  </Button>
                  <Button v-if="profileLogoSrc && canEditProfile" type="button" variant="ghost" size="sm" class="text-destructive" :disabled="logoBusy || profileLoading || savingProfile" @click="removeLogo">
                    Hapus
                  </Button>
                </div>
              </div>
            </div>
            <div class="space-y-1.5">
              <Label for="store-name">Nama Toko</Label>
              <Input id="store-name" v-model="name" placeholder="Nama toko" :disabled="!canEditProfile || !profileReady || profileLoading || savingProfile" />
            </div>
            <div class="space-y-1.5">
              <Label for="store-owner">Pemilik</Label>
              <Input id="store-owner" v-model="owner" placeholder="Nama pemilik" :disabled="!canEditProfile || !profileReady || profileLoading || savingProfile" />
            </div>
            <p v-if="profileLoading" class="text-xs text-muted-foreground" role="status">Memuat profil outlet dari cloud…</p>
            <p v-if="profileError" class="text-xs text-destructive" role="alert">{{ profileError }}</p>
            <Button v-if="profileLoadFailed && account.currentStoreId" type="button" variant="outline" class="w-full" @click="retryLoadProfile">Coba muat ulang profil</Button>
            <Button v-if="canEditProfile" class="w-full gap-2" :disabled="savingProfile || profileLoading || !profileReady" @click="saveProfile">
              <Save class="size-4" />
              {{ savingProfile ? 'Menyimpan…' : savedFlash ? 'Tersimpan!' : 'Simpan Profil' }}
            </Button>
            <p v-else class="text-xs text-muted-foreground">Profil outlet dikelola Owner.</p>
          </CardContent>
        </Card>
      </section>

      <!-- Pembayaran QRIS -->
      <section class="space-y-3">
        <p class="px-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
          Pembayaran QRIS
        </p>
        <Card>
          <CardContent class="space-y-4 p-4">
            <!-- Upload QRIS statis -->
            <div class="flex items-center gap-4">
              <div class="flex size-16 shrink-0 items-center justify-center overflow-hidden rounded-2xl border border-border bg-white text-muted-foreground">
                <img v-if="qrisPreview" :src="qrisPreview" alt="QRIS" class="size-full object-contain p-0.5" />
                <QrCode v-else class="size-6" />
              </div>
              <div class="min-w-0 flex-1 space-y-1.5">
                <p class="text-sm font-medium">QRIS Statis Toko</p>
                <p class="text-xs text-muted-foreground">
                  Upload gambar QRIS toko sekali. Dipakai untuk menerima pembayaran.
                </p>
                <div class="flex items-center gap-2 pt-0.5">
                  <Button type="button" variant="outline" size="sm" class="gap-1.5" :disabled="qrisBusy" @click="chooseQris">
                    <Loader2 v-if="qrisBusy" class="size-3.5 animate-spin" />
                    <ImagePlus v-else class="size-3.5" />
                    {{ qrisPayload ? 'Ganti' : 'Upload QRIS' }}
                  </Button>
                  <Button v-if="qrisPayload" type="button" variant="ghost" size="sm" class="text-destructive" @click="removeQris">
                    Hapus
                  </Button>
                </div>
              </div>
            </div>
            <p v-if="qrisError" class="text-xs text-destructive">{{ qrisError }}</p>

            <!-- Toggle dinamis -->
            <div class="flex items-start gap-3 border-t border-border pt-4">
              <div class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                <QrCode class="size-5" />
              </div>
              <div class="flex-1">
                <p class="text-sm font-medium">QRIS Dinamis</p>
                <p class="text-xs text-muted-foreground">
                  Saat pembeli bayar pakai QRIS, nominal tagihan otomatis dimasukkan ke
                  kode QR — pembeli scan langsung dengan jumlah pas, tanpa ketik manual.
                </p>
              </div>
              <Switch
                :model-value="qrisDynamic"
                :disabled="!qrisPayload"
                @update:model-value="settings.setQrisDynamic($event)"
              />
            </div>
            <p v-if="!qrisPayload" class="text-xs text-muted-foreground">
              Upload QRIS statis dulu untuk mengaktifkan mode dinamis.
            </p>
          </CardContent>
        </Card>
      </section>

      <!-- Keamanan -->
      <section class="space-y-3">
        <p class="px-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
          Keamanan
        </p>
        <Card>
          <CardContent class="divide-y divide-border p-0">
            <div class="flex items-center gap-3 p-4">
              <div class="flex size-10 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                <Lock class="size-5" />
              </div>
              <div class="flex-1">
                <p class="text-sm font-medium">Aktifkan Login</p>
                <p class="text-xs text-muted-foreground">
                  Default nonaktif. Kunci app dengan PIN 6 digit.
                </p>
              </div>
              <Switch :model-value="loginEnabled" @update:model-value="onToggleLogin" />
            </div>
            <button
              v-if="loginEnabled && hasPin"
              type="button"
              class="flex w-full items-center gap-3 p-4 text-left transition active:bg-accent"
              @click="openPinSheet('change')"
            >
              <div class="flex size-10 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                <KeyRound class="size-5" />
              </div>
              <div class="flex-1">
                <p class="text-sm font-medium">Ubah PIN</p>
                <p class="text-xs text-muted-foreground">Ganti PIN 6 digit</p>
              </div>
            </button>
            <button
              v-if="loginEnabled && hasPin"
              type="button"
              class="flex w-full items-center gap-3 p-4 text-left transition active:bg-accent"
              @click="lockNow"
            >
              <div class="flex size-10 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                <LockKeyhole class="size-5" />
              </div>
              <div class="flex-1">
                <p class="text-sm font-medium">Kunci Sekarang</p>
                <p class="text-xs text-muted-foreground">Kembali ke layar PIN</p>
              </div>
            </button>
            <div class="flex items-center gap-3 p-4">
              <div class="flex size-10 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                <Moon class="size-5" />
              </div>
              <div class="flex-1">
                <p class="text-sm font-medium">Mode Gelap</p>
                <p class="text-xs text-muted-foreground">Tampilan gelap</p>
              </div>
              <Switch :model-value="theme === 'dark'" @update:model-value="settings.toggleTheme()" />
            </div>
          </CardContent>
        </Card>
      </section>

      <!-- Tampilan / Splash -->
      <section class="space-y-3">
        <p class="px-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
          Splash Screen
        </p>
        <Card>
          <CardContent class="space-y-4 p-4">
            <div class="flex items-center gap-3">
              <div class="flex size-10 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                <Sparkles class="size-5" />
              </div>
              <div class="flex-1">
                <p class="text-sm font-medium">Tampilkan Splash</p>
                <p class="text-xs text-muted-foreground">Layar pembuka logo saat app dibuka.</p>
              </div>
              <Switch :model-value="splashEnabled" @update:model-value="settings.setSplash({ enabled: $event })" />
            </div>

            <div v-if="splashEnabled" class="space-y-2">
              <p class="text-xs font-medium text-muted-foreground">Latar</p>
              <div class="grid grid-cols-3 gap-2">
                <button
                  v-for="bg in SPLASH_BGS"
                  :key="bg.id"
                  type="button"
                  class="relative overflow-hidden rounded-xl border p-1 transition"
                  :class="splashBg === bg.id ? 'border-primary ring-2 ring-primary/30' : 'border-border'"
                  @click="settings.setSplash({ bg: bg.id })"
                >
                  <span class="flex h-12 items-center justify-center rounded-lg" :class="bg.swatch">
                    <Check v-if="splashBg === bg.id" class="size-4 text-white drop-shadow" />
                  </span>
                  <span class="mt-1 block text-center text-xs">{{ bg.label }}</span>
                </button>
              </div>
            </div>
          </CardContent>
        </Card>
      </section>

      <!-- Informasi aplikasi dan pembuat -->
      <div class="space-y-1 pb-3 text-center text-xs text-muted-foreground">
        <p class="font-semibold text-foreground">POSIR - POS Kasir Pintar</p>
        <p>Dibuat oleh Carubra Studio</p>
        <a href="https://carubra.com" target="_blank" rel="noopener noreferrer" class="inline-block font-medium text-primary underline-offset-4 hover:underline">carubra.com</a>
        <p class="flex items-center justify-center gap-1 pt-1"><Smartphone class="size-3.5" /> Device: {{ devicePrefix }} · v{{ appVersion }}</p>
      </div>
    </div>

    <!-- Sheet buat/ubah PIN -->
    <BottomSheet
      :open="pinSheetOpen"
      :title="pinMode === 'change' ? 'Ubah PIN' : 'Buat PIN'"
      @update:open="pinSheetOpen = $event"
    >
      <div class="flex flex-col items-center gap-8 px-5 pb-8 pt-4">
        <p class="text-sm text-muted-foreground">
          {{ pinError ? 'PIN tidak cocok, ulangi' : pinStep === 'enter' ? 'Masukkan PIN 6 digit baru' : 'Ulangi PIN untuk konfirmasi' }}
        </p>
        <PinPad
          v-model="pinValue"
          :length="PIN_LEN"
          :error="pinError"
          @complete="onPinComplete"
        />
      </div>
    </BottomSheet>
  </div>
</template>
