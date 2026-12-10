<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { Network } from '@capacitor/network'
import { ArrowLeft, ArrowRight, Check, Loader2, LogOut, WifiOff } from 'lucide-vue-next'
import { useAccountStore } from '@/stores/account'
import { useSyncStore } from '@/stores/sync'
import { SyncEngine } from '@/services/sync/SyncEngine'
import type { OnboardingDraft } from '@/services/api/client'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'

const account = useAccountStore()
const sync = useSyncStore()
const router = useRouter()
const step = ref<1 | 2>(1)
const loading = ref(true)
const sending = ref(false)
const leaving = ref(false)
const offline = ref(false)
const fieldErrors = ref<Partial<Record<keyof OnboardingDraft, string>>>({})
const errorSummary = ref<HTMLElement | null>(null)
const logoutError = ref('')
const fields = ref<Record<keyof OnboardingDraft, string>>({
  owner_name: '',
  owner_phone: '',
  business_name: '',
  business_type: '',
  store_name: '',
  store_address: '',
  store_phone: '',
})

const firstError = computed(() => Object.keys(fieldErrors.value)[0] as keyof OnboardingDraft | undefined)

function fillDraft(draft: OnboardingDraft | undefined) {
  if (draft) fields.value = Object.fromEntries(Object.entries(draft).map(([key, value]) => [key, value ?? ''])) as Record<keyof OnboardingDraft, string>
  if (!fields.value.owner_name) fields.value.owner_name = account.user?.name ?? ''
}

async function checkNetwork(): Promise<boolean> {
  offline.value = !(await Network.getStatus()).connected
  return !offline.value
}

async function loadDraft() {
  loading.value = true
  fillDraft(account.onboarding?.draft)
  try {
    if (await checkNetwork() && await account.refreshOnboarding()) {
      if (!account.isOnboardingPending) {
        await router.replace(account.storeSelectionRequired ? '/stores/select' : '/')
        return
      }
      fillDraft(account.onboarding?.draft)
    }
  } finally {
    loading.value = false
  }
}

onMounted(() => { void loadDraft() })

async function showErrors() {
  await nextTick()
  errorSummary.value?.focus()
}

function validate(): boolean {
  fieldErrors.value = {}
  const required: (keyof OnboardingDraft)[] = step.value === 1
    ? ['owner_name']
    : ['business_name', 'business_type', 'store_name', 'store_address']
  for (const key of required) {
    if (!fields.value[key]?.trim()) fieldErrors.value[key] = 'Wajib diisi.'
  }
  return Object.keys(fieldErrors.value).length === 0
}

async function next() {
  if (sending.value) return
  if (!validate()) return showErrors()
  if (!(await checkNetwork())) return
  sending.value = true
  try {
    // Kirim seluruh draft setiap tahap; server tetap jadi sumber data saat login ulang.
    const draft = Object.fromEntries(
      Object.entries(fields.value).filter(([key, value]) =>
        (step.value === 2 || key === 'owner_name' || key === 'owner_phone') && value.trim().length > 0,
      ),
    ) as Partial<OnboardingDraft>
    if (!(await account.saveOnboarding(draft))) {
      fieldErrors.value = account.onboardingErrors as Partial<Record<keyof OnboardingDraft, string>>
      if (fieldErrors.value.owner_name || fieldErrors.value.owner_phone) step.value = 1
      if (Object.keys(fieldErrors.value).length) await showErrors()
      return
    }
    if (step.value === 1) {
      step.value = 2
      return
    }
    if (!(await account.completeOnboarding())) return
    if (account.isRecoveryRequired) {
      await router.replace('/connect')
      return
    }
    if (account.storeSelectionRequired) {
      await router.replace('/stores/select')
      return
    }
    await sync.start()
    await sync.syncNow()
    await router.replace('/')
  } finally {
    sending.value = false
  }
}

async function leave() {
  if (sending.value || leaving.value) return
  logoutError.value = ''
  leaving.value = true
  try {
    await sync.refreshPending()
    if (!account.isRecoveryRequired && !account.currentStoreId
      && account.previousStoreId
      && account.previousUserId === String(account.user?.id ?? '')
      && account.stores.some((store) => String(store.id) === account.previousStoreId)) {
      if (!(await account.selectStore(account.previousStoreId))) {
        logoutError.value = account.error ?? 'Outlet asal belum dapat dibuka; data tetap tersimpan.'
        return
      }
    }
    if (!account.currentStoreId && (sync.pending || sync.failedCount || sync.evidencePending)) {
      logoutError.value = 'Perangkat masih memiliki antrean lokal tanpa outlet asal aktif. Akun tetap masuk; buka pemulihan dan masuk dengan akun/outlet asal. Data tidak dihapus.'
      if (account.isRecoveryRequired) await router.replace('/connect')
      return
    }
    if (account.currentStoreId && !account.isRecoveryRequired) await sync.flushBeforeLogout()
    await SyncEngine.duringOutletTransition(async () => {
      await sync.stop()
      await account.logout()
    })
    await router.replace('/connect')
  } catch (error) {
    logoutError.value = error instanceof Error ? error.message : 'Belum dapat keluar dengan aman. Data tetap tersimpan.'
  } finally {
    leaving.value = false
  }
}
</script>

<template>
  <div class="min-h-full bg-background px-4 pb-[max(32px,env(safe-area-inset-bottom))] pt-[max(24px,env(safe-area-inset-top))] sm:px-8">
    <div class="mx-auto w-full max-w-xl space-y-6 py-4 sm:py-10">
      <header class="flex items-start justify-between gap-4">
        <div class="space-y-2">
          <p class="text-sm font-semibold text-primary">POSIR · PERSIAPAN AKUN</p>
          <h1 class="text-2xl font-semibold text-foreground sm:text-3xl">Siapkan tokomu</h1>
          <p class="text-sm leading-relaxed text-muted-foreground">Lengkapi data pemilik dan usaha sebelum mulai memakai kasir.</p>
        </div>
        <button type="button" class="flex min-h-12 min-w-12 items-center justify-center rounded-xl border border-border text-foreground transition-colors active:bg-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring" aria-label="Keluar dari akun" :disabled="sending || leaving" @click="leave"><Loader2 v-if="leaving" class="size-5 animate-spin" aria-hidden="true" /><LogOut v-else class="size-5" aria-hidden="true" /></button>
      </header>

      <div v-if="logoutError" class="rounded-xl border border-warning/50 bg-warning/10 p-4 text-sm text-foreground" role="alert">{{ logoutError }}</div>

      <div class="flex items-center gap-3" aria-label="Tahap persiapan">
        <div v-for="number in 2" :key="number" class="flex min-w-0 flex-1 items-center gap-2">
          <span class="flex size-8 shrink-0 items-center justify-center rounded-full text-sm font-semibold" :class="step >= number ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground'">{{ number }}</span>
          <span class="text-sm font-medium" :class="step >= number ? 'text-foreground' : 'text-muted-foreground'">{{ number === 1 ? 'Pemilik' : 'Usaha & toko' }}</span>
        </div>
      </div>

      <div v-if="offline" class="rounded-xl border border-warning/60 bg-warning/10 p-4 text-sm text-foreground" role="alert">
        <WifiOff class="mb-2 size-5" aria-hidden="true" /> Persiapan toko memerlukan internet. Data yang sudah disimpan tetap aman; sambungkan perangkat lalu coba lagi.
        <Button type="button" variant="outline" class="mt-3 min-h-12 w-full" :disabled="loading" @click="loadDraft">Coba sambungkan lagi</Button>
      </div>

      <div v-if="loading" class="flex min-h-56 items-center justify-center gap-3 text-sm text-muted-foreground" role="status"><Loader2 class="size-5 animate-spin" aria-hidden="true" /> Memuat data toko…</div>
      <form v-else class="space-y-6 rounded-2xl border border-border bg-card p-5 sm:p-8" @submit.prevent="next">
        <div class="space-y-1">
          <h2 class="text-xl font-semibold">{{ step === 1 ? 'Data pemilik' : 'Data usaha & toko' }}</h2>
          <p class="text-sm leading-relaxed text-muted-foreground">{{ step === 1 ? 'Nama pemilik membantu pengelolaan akun dan akses tim.' : 'Nama dan alamat toko akan muncul di pengaturan cabang pertamamu.' }}</p>
        </div>

        <div v-if="firstError" ref="errorSummary" tabindex="-1" class="rounded-lg border border-destructive bg-destructive/10 p-3 text-sm text-destructive focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring" role="alert">Periksa data berikut. <a class="font-medium underline" :href="`#${firstError}`">Buka kolom yang perlu diisi.</a></div>
        <p v-if="account.error" class="rounded-lg border border-destructive bg-destructive/10 p-3 text-sm text-destructive" role="alert">{{ account.error }} Periksa isian atau coba lagi setelah koneksi pulih.</p>

        <div v-if="step === 1" class="space-y-5">
          <div class="space-y-2"><Label for="owner_name">Nama pemilik *</Label><Input id="owner_name" v-model="fields.owner_name" class="min-h-12 text-base" autocomplete="name" :aria-invalid="!!fieldErrors.owner_name" aria-describedby="owner_name_error" /><p v-if="fieldErrors.owner_name" id="owner_name_error" class="text-sm text-destructive" role="alert">{{ fieldErrors.owner_name }}</p></div>
          <div class="space-y-2"><Label for="owner_phone">Nomor telepon pemilik</Label><Input id="owner_phone" v-model="fields.owner_phone" class="min-h-12 text-base" type="tel" inputmode="tel" autocomplete="tel" placeholder="08…" /></div>
        </div>
        <div v-else class="space-y-5">
          <div class="space-y-2"><Label for="business_name">Nama usaha *</Label><Input id="business_name" v-model="fields.business_name" class="min-h-12 text-base" autocomplete="organization" :aria-invalid="!!fieldErrors.business_name" aria-describedby="business_name_error" /><p v-if="fieldErrors.business_name" id="business_name_error" class="text-sm text-destructive" role="alert">{{ fieldErrors.business_name }}</p></div>
          <div class="space-y-2"><Label for="business_type">Jenis usaha *</Label><select id="business_type" v-model="fields.business_type" class="min-h-12 w-full rounded-lg border border-input bg-background px-3 text-base text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring" :aria-invalid="!!fieldErrors.business_type" aria-describedby="business_type_error"><option value="" disabled>Pilih jenis usaha</option><option value="cafe">Kafe / restoran</option><option value="retail">Toko ritel</option><option value="umkm">UMKM lainnya</option></select><p v-if="fieldErrors.business_type" id="business_type_error" class="text-sm text-destructive" role="alert">{{ fieldErrors.business_type }}</p></div>
          <div class="space-y-2"><Label for="store_name">Nama toko / cabang pertama *</Label><Input id="store_name" v-model="fields.store_name" class="min-h-12 text-base" autocomplete="organization" :aria-invalid="!!fieldErrors.store_name" aria-describedby="store_name_error" /><p v-if="fieldErrors.store_name" id="store_name_error" class="text-sm text-destructive" role="alert">{{ fieldErrors.store_name }}</p></div>
          <div class="space-y-2"><Label for="store_address">Alamat toko *</Label><textarea id="store_address" v-model="fields.store_address" rows="3" autocomplete="street-address" class="w-full rounded-lg border border-input bg-background p-3 text-base text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring" :aria-invalid="!!fieldErrors.store_address" aria-describedby="store_address_error" /><p v-if="fieldErrors.store_address" id="store_address_error" class="text-sm text-destructive" role="alert">{{ fieldErrors.store_address }}</p></div>
          <div class="space-y-2"><Label for="store_phone">Nomor telepon toko</Label><Input id="store_phone" v-model="fields.store_phone" class="min-h-12 text-base" type="tel" inputmode="tel" placeholder="08…" /></div>
        </div>

        <div class="flex flex-wrap gap-3 border-t border-border pt-5">
          <Button v-if="step === 2" type="button" variant="outline" class="min-h-12 flex-1" :disabled="sending" @click="step = 1"><ArrowLeft class="size-4" aria-hidden="true" /> Kembali</Button>
          <Button type="submit" class="min-h-12 flex-1" :disabled="sending || offline"><Loader2 v-if="sending" class="size-4 animate-spin" aria-hidden="true" /><Check v-else-if="step === 2" class="size-4" aria-hidden="true" /><ArrowRight v-else class="size-4" aria-hidden="true" /> {{ sending ? 'Menyimpan…' : step === 1 ? 'Simpan & lanjut' : 'Selesaikan setup' }}</Button>
        </div>
      </form>
      <p class="text-center text-sm text-muted-foreground">Tersimpan di akun cloud, tersedia lagi saat kamu masuk dari perangkat lain.</p>
    </div>
  </div>
</template>
