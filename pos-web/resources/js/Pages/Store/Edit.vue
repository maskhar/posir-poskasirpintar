<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { AlertTriangle, Crown, FileWarning, Pencil, Plus, ReceiptText, RotateCcw, Store as StoreIcon, Trash2 } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import Button from '@/Components/ui/Button.vue'
import Card from '@/Components/ui/Card.vue'
import Badge from '@/Components/ui/Badge.vue'
import FormField from '@/Components/ui/FormField.vue'
import Input from '@/Components/ui/Input.vue'
import type { SharedProps } from '@/types'

interface Member {
  id: number
  name: string
  email: string
  phone: string | null
  avatar_url: string | null
  role: string
  is_owner: boolean
  can_edit: boolean
}

const props = defineProps<{
  store: { id: number; name: string; owner_id: number; created_at: string; address?: string | null; phone?: string | null; attendance_latitude?: number | string | null; attendance_longitude?: number | string | null; attendance_radius_m?: number | null }
  members: Member[]
  can_update: boolean
  destructive_actions_enabled: boolean
  can_delete_outlet: boolean
}>()

const page = usePage<SharedProps>()
const outlets = page.props.auth.stores ?? []
const form = useForm({
  name: props.store.name,
  address: props.store.address ?? '',
  phone: props.store.phone ?? '',
  attendance_latitude: props.store.attendance_latitude == null ? '' : String(props.store.attendance_latitude),
  attendance_longitude: props.store.attendance_longitude == null ? '' : String(props.store.attendance_longitude),
  attendance_radius_m: props.store.attendance_radius_m ?? 100,
})
const locationMessage = ref('')
type LifecycleAction = 'report_reset' | 'hard_reset' | 'delete'
interface LifecycleImpact {
  store_id: number
  store_name: string
  counts: Record<string, number>
  private_attendance_photos?: { files: number; bytes: number }
  impact_hash: string
  warning: string
  backup_warning: string
}
const activeLifecycleAction = ref<LifecycleAction | null>(null)
const lifecycleImpact = ref<LifecycleImpact | null>(null)
const lifecycleImpactError = ref('')
const lifecycleImpactLoading = ref(false)
const lifecycleForms = {
  report_reset: useForm({ confirmation_name: '', confirmation_phrase: '', password: '', reason: '', backup_reference: '', acknowledge_irreversible: false, impact_hash: '' }),
  hard_reset: useForm({ confirmation_name: '', confirmation_phrase: '', password: '', reason: '', backup_reference: '', acknowledge_irreversible: false, impact_hash: '' }),
  delete: useForm({ confirmation_name: '', confirmation_phrase: '', password: '', reason: '', backup_reference: '', acknowledge_irreversible: false, impact_hash: '' }),
}

const ROLE_LABELS: Record<string, string> = { owner: 'Pemilik', cashier: 'Kasir', employee: 'Karyawan · Absensi' }

function switchOutlet(id: number) {
  if (id === props.store.id) return
  // The current page owns store-scoped form state; reset it after switching
  // so fields from the previous outlet cannot be saved to this one.
  router.post(route('stores.switch', id), {}, { preserveScroll: true, preserveState: false })
}

function useCurrentLocation() {
  locationMessage.value = ''
  if (!navigator.geolocation) {
    locationMessage.value = 'Perangkat atau browser tidak mendukung lokasi.'
    return
  }

  navigator.geolocation.getCurrentPosition(
    ({ coords }) => {
      form.attendance_latitude = coords.latitude.toFixed(7)
      form.attendance_longitude = coords.longitude.toFixed(7)
      locationMessage.value = `Lokasi terisi. Akurasi perangkat ±${Math.round(coords.accuracy)} m; periksa pin sebelum menyimpan.`
    },
    (error) => {
      locationMessage.value = error.code === error.PERMISSION_DENIED
        ? 'Izin lokasi ditolak. Izinkan lokasi atau masukkan koordinat manual.'
        : 'Lokasi gagal dibaca. Coba lagi atau masukkan koordinat manual.'
    },
    { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 },
  )
}

async function openLifecycleAction(action: LifecycleAction) {
  activeLifecycleAction.value = action
  lifecycleImpact.value = null
  lifecycleImpactError.value = ''
  lifecycleImpactLoading.value = true
  const targetForm = lifecycleForms[action]
  targetForm.reset()
  targetForm.clearErrors()
  try {
    const response = await fetch(route('store.lifecycle-impact'), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
    const payload = await response.json()
    if (!response.ok) throw new Error(payload.message || 'Dampak tindakan tidak dapat dimuat.')
    lifecycleImpact.value = payload as LifecycleImpact
    targetForm.impact_hash = lifecycleImpact.value.impact_hash
  } catch (error) {
    lifecycleImpactError.value = error instanceof Error ? error.message : 'Dampak tindakan tidak dapat dimuat.'
  } finally {
    lifecycleImpactLoading.value = false
  }
}

function closeLifecycleAction() {
  activeLifecycleAction.value = null
  lifecycleImpact.value = null
  lifecycleImpactError.value = ''
}

function submitLifecycleAction(action: LifecycleAction) {
  const targetForm = lifecycleForms[action]
  if (action === 'report_reset') targetForm.post(route('store.report-reset'), { onFinish: () => targetForm.reset('password') })
  else if (action === 'hard_reset') targetForm.post(route('store.hard-reset'), { onFinish: () => targetForm.reset('password') })
  else targetForm.delete(route('store.delete-permanent'), { onFinish: () => targetForm.reset('password') })
}

function submitActiveLifecycleAction() {
  if (activeLifecycleAction.value) submitLifecycleAction(activeLifecycleAction.value)
}

const activeLifecycleForm = computed(() => activeLifecycleAction.value ? lifecycleForms[activeLifecycleAction.value] : null)
const activeActionPhrase = computed(() => {
  const prefix = activeLifecycleAction.value === 'report_reset' ? 'LAPORAN' : activeLifecycleAction.value === 'hard_reset' ? 'RESET' : 'HAPUS'
  return `${prefix} ${props.store.id}`
})
const activeActionLabel = computed(() => ({
  report_reset: 'Reset laporan', hard_reset: 'Hard reset outlet', delete: 'Hapus outlet permanen',
}[activeLifecycleAction.value ?? 'report_reset']))
const activeActionSubmitLabel = computed(() => ({
  report_reset: 'Reset laporan dan buat ID baru', hard_reset: 'Hard reset dan buat outlet baru', delete: 'Hapus outlet permanen',
}[activeLifecycleAction.value ?? 'report_reset']))
const activeActionIsProcessing = computed(() => activeLifecycleForm.value?.processing ?? false)
const activeActionCanSubmit = computed(() => {
  const form = activeLifecycleForm.value
  return !!form && props.destructive_actions_enabled && !!lifecycleImpact.value
    && form.confirmation_name === props.store.name
    && form.confirmation_phrase === activeActionPhrase.value
    && !!form.password && form.reason.trim().length >= 10
    && form.backup_reference.trim().length >= 8 && form.acknowledge_irreversible
})

const lifecycleLabels: Record<string, string> = {
  sale_void_approval_requests: 'Permintaan konfirmasi void', sale_voids: 'Void transaksi',
  sale_refunds: 'Refund', sale_payment_evidence: 'Bukti pembayaran',
  cashier_sale_stock_movements: 'Pergerakan stok penjualan', cashier_stock_conflicts: 'Konflik stok',
  web_pos_idempotency: 'Kunci transaksi POS Web', sync_accepted_envelopes: 'Riwayat sinkronisasi',
  sale_items: 'Rincian transaksi', sales: 'Transaksi', cashflow_entries: 'Arus kas',
  cashier_sessions: 'Sesi kasir', attendance_records: 'Riwayat absensi',
  legacy_sync_previews: 'Pratinjau pemulihan lama',
  categories: 'Kategori produk', products: 'Produk dan stok', media: 'Gambar dan media produk',
  cashflow_categories: 'Kategori arus kas', store_pos_settings: 'Pengaturan outlet',
  discount_vouchers: 'Voucher', modifier_groups: 'Grup variasi',
  modifier_options: 'Pilihan variasi', product_modifier_groups: 'Hubungan variasi produk',
}
const lifecycleImpactRows = computed(() => [
  ...Object.entries(lifecycleImpact.value?.counts ?? {}).map(([key, count]) => [lifecycleLabels[key] ?? key, count] as const),
  ...(lifecycleImpact.value?.private_attendance_photos
    ? [['Foto selfie absensi', lifecycleImpact.value.private_attendance_photos.files] as const]
    : []),
])
</script>

<template>
  <AppLayout title="Pengaturan Toko">
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-border bg-surface-raised p-4">
      <div>
        <h2 class="text-sm font-semibold text-ink">Outlet yang terhubung</h2>
        <p class="mt-1 text-xs text-ink-muted">Pindah ke outlet lain, tambahkan cabang, atau atur identitas dan struk outlet aktif.</p>
      </div>
      <div class="flex flex-wrap gap-2">
        <Button v-if="can_update" as="link" :href="route('store.receipt-settings.edit')" variant="outline" class="min-h-11">
          <ReceiptText class="size-4" aria-hidden="true" /> Struk & QRIS
        </Button>
        <Button v-if="can_update" as="link" :href="route('stores.create')" variant="primary" class="min-h-11">
          <Plus class="size-4" aria-hidden="true" /> Tambah outlet
        </Button>
      </div>
    </div>
    <Card title="Daftar outlet" :description="`${outlets.length} outlet memiliki akses untuk akun ini`" class="mb-5">
      <ul class="grid gap-3 md:grid-cols-2">
        <li v-for="outlet in outlets" :key="outlet.id" class="flex min-h-16 items-center gap-3 rounded-xl border border-border p-3">
          <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-soft text-brand"><StoreIcon class="size-5" aria-hidden="true" /></span>
          <span class="min-w-0 flex-1">
            <span class="block truncate text-sm font-semibold text-ink">{{ outlet.name }}</span>
            <span class="mt-1 block text-xs text-ink-muted">{{ ROLE_LABELS[outlet.role] ?? outlet.role }}<template v-if="outlet.id === store.id"> · Outlet aktif</template></span>
          </span>
          <Button v-if="outlet.id !== store.id" variant="outline" size="sm" class="min-h-11" @click="switchOutlet(outlet.id)">Pindah</Button>
          <Badge v-else tone="brand">Aktif</Badge>
        </li>
      </ul>
      <p v-if="!outlets.length" class="text-sm text-ink-muted">Tidak ada outlet aktif di akun ini.</p>
    </Card>
    <div class="grid gap-4 lg:grid-cols-2">
      <Card title="Identitas outlet" description="Nama, alamat, dan nomor ini dapat dicetak di struk outlet.">
        <form class="space-y-4" @submit.prevent="form.put(route('store.update'))">
          <FormField label="Nama toko" required :error="form.errors.name">
            <Input v-model="form.name" :disabled="!can_update" :invalid="!!form.errors.name" />
          </FormField>
          <FormField label="Alamat outlet" :error="form.errors.address">
            <textarea v-model.trim="form.address" rows="3" :disabled="!can_update"
              class="w-full rounded-xl border border-border-strong bg-surface-raised p-3 text-sm text-ink focus:border-brand focus:outline-none disabled:opacity-60"
              placeholder="Alamat yang dicetak pada struk" />
          </FormField>
          <FormField label="Nomor telepon outlet" hint="Opsional." :error="form.errors.phone">
            <Input v-model.trim="form.phone" type="tel" autocomplete="tel" inputmode="tel" :disabled="!can_update" placeholder="08xxxxxxxxxx" />
          </FormField>

          <div class="space-y-3 border-t border-border pt-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
              <div>
                <h3 class="text-sm font-semibold text-ink">Titik lokasi absensi</h3>
                <p class="mt-1 text-xs text-ink-muted">Lokasi ini jadi acuan jarak saat Kasir atau karyawan absen.</p>
              </div>
              <Button type="button" variant="outline" :disabled="!can_update" @click="useCurrentLocation">Gunakan lokasi perangkat</Button>
            </div>
            <p v-if="locationMessage" class="text-xs text-ink-muted" role="status">{{ locationMessage }}</p>
            <div class="grid gap-3 sm:grid-cols-2">
              <FormField label="Latitude" hint="Contoh: -6.2000000" :error="form.errors.attendance_latitude">
                <Input v-model="form.attendance_latitude" type="number" min="-90" max="90" step="0.0000001" :disabled="!can_update" :invalid="!!form.errors.attendance_latitude" inputmode="decimal" />
              </FormField>
              <FormField label="Longitude" hint="Contoh: 106.8166667" :error="form.errors.attendance_longitude">
                <Input v-model="form.attendance_longitude" type="number" min="-180" max="180" step="0.0000001" :disabled="!can_update" :invalid="!!form.errors.attendance_longitude" inputmode="decimal" />
              </FormField>
            </div>
            <FormField label="Radius verifikasi (meter)" hint="Jarak di luar radius akan ditandai untuk pemeriksaan Owner." :error="form.errors.attendance_radius_m">
              <Input v-model.number="form.attendance_radius_m" type="number" min="25" max="5000" step="1" :disabled="!can_update" :invalid="!!form.errors.attendance_radius_m" inputmode="numeric" />
            </FormField>
          </div>

          <p v-if="!can_update" class="text-xs text-ink-subtle">
            Hanya pemilik toko yang bisa mengubah pengaturan ini.
          </p>
          <Button v-else type="submit" :disabled="form.processing">Simpan</Button>
        </form>
      </Card>

      <Card title="Anggota" :description="`${members.length} orang punya akses ke toko ini`">
        <ul class="divide-y divide-border">
          <li v-for="member in members" :key="member.id" class="flex flex-wrap items-center gap-3 py-3 first:pt-0">
            <img
              v-if="member.avatar_url"
              :src="member.avatar_url"
              :alt="member.name"
              class="size-9 shrink-0 rounded-full object-cover"
            />
            <div
              v-else
              class="flex size-9 shrink-0 items-center justify-center rounded-full bg-surface-sunken text-xs font-semibold text-ink-muted"
            >
              {{ member.name.charAt(0).toUpperCase() }}
            </div>
            <div class="min-w-0 flex-1">
              <p class="truncate text-sm font-medium text-ink">{{ member.name }}</p>
              <p class="truncate text-xs text-ink-subtle">{{ member.email }}</p>
            </div>
            <Badge :tone="member.is_owner ? 'brand' : 'neutral'">
              <Crown v-if="member.is_owner" class="size-3" />
              {{ ROLE_LABELS[member.role] ?? member.role }}
            </Badge>
            <Button
              v-if="can_update && member.can_edit"
              as="link"
              :href="route('store.members.index') + '?edit=' + member.id"
              variant="outline"
              size="sm"
              :aria-label="'Edit profil ' + member.name"
            >
              <Pencil class="size-3.5" aria-hidden="true" /> Edit
            </Button>
          </li>
        </ul>

        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-surface-sunken px-3 py-3">
          <p class="text-xs text-ink-muted">Tambahkan Kasir untuk POS atau Karyawan khusus absensi; tiap anggota memakai akun sendiri.</p>
          <Button
            v-if="can_update"
            as="link"
            :href="route('store.members.index')"
            variant="outline"
            size="sm"
          >
            Kelola anggota
          </Button>
        </div>
      </Card>
    </div>

    <Card title="Pengelolaan data outlet" description="Reset data atau hapus outlet. Tindakan ini permanen dan memutus antrean sinkronisasi dari ID lama." class="mt-5 border-danger/40">
      <div class="space-y-4">
        <div class="rounded-xl border border-warning/40 bg-warning/10 p-3 text-sm text-ink">
          <p class="font-semibold">Sebelum melanjutkan</p>
          <p class="mt-1 text-xs text-ink-muted">Hubungkan semua perangkat dan pastikan antrean transaksi sudah tersinkron. Simpan backup database dan storage di luar server. Reset membuat outlet pengganti dengan ID baru; data lokal lama tidak akan disinkronkan ke outlet baru.</p>
        </div>
        <div v-if="!destructive_actions_enabled" class="rounded-xl border border-border bg-surface-sunken p-3 text-xs text-ink-muted">
          Aksi dinonaktifkan. Operator harus memverifikasi backup lalu mengaktifkan <code>STORE_DESTRUCTIVE_ACTIONS_ENABLED</code> pada deployment.
        </div>
        <div class="flex flex-wrap gap-2">
          <Button type="button" variant="danger" :disabled="!can_update || !destructive_actions_enabled" @click="openLifecycleAction('report_reset')">
            <FileWarning class="size-4" aria-hidden="true" /> Reset laporan
          </Button>
          <Button type="button" variant="danger" :disabled="!can_update || !destructive_actions_enabled" @click="openLifecycleAction('hard_reset')">
            <RotateCcw class="size-4" aria-hidden="true" /> Hard reset outlet
          </Button>
          <Button type="button" variant="danger" :disabled="!can_update || !can_delete_outlet || !destructive_actions_enabled" @click="openLifecycleAction('delete')">
            <Trash2 class="size-4" aria-hidden="true" /> Hapus outlet permanen
          </Button>
        </div>
        <p v-if="!can_delete_outlet" class="text-xs text-ink-muted">Outlet terakhir tidak dapat dihapus di sini agar akun Owner tidak terkunci tanpa outlet.</p>
      </div>
    </Card>

    <div v-if="activeLifecycleAction" class="fixed inset-0 z-50 grid place-items-center overflow-y-auto bg-black/60 p-4" role="dialog" aria-modal="true" :aria-label="activeActionLabel">
      <section class="my-auto w-full max-w-2xl rounded-2xl border border-danger/40 bg-surface-raised p-5 shadow-2xl">
        <div class="mb-4 flex items-start gap-3">
          <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-danger/10 text-danger"><AlertTriangle class="size-5" aria-hidden="true" /></span>
          <div class="min-w-0 flex-1">
            <h2 class="text-base font-semibold text-ink">{{ activeActionLabel }} · {{ store.name }}</h2>
            <p class="mt-1 text-sm text-ink-muted">
              {{ activeLifecycleAction === 'report_reset' ? 'Laporan transaksi, sesi, void/refund, arus kas, dan absensi beserta foto selfie dihapus. Produk, stok, variasi, voucher, dan pengaturan dipindahkan ke outlet dengan ID baru.' : activeLifecycleAction === 'hard_reset' ? 'Semua data outlet, termasuk produk, gambar, transaksi, absensi, foto selfie, sesi, dan pengaturan akan dihapus. Outlet pengganti memakai ID baru.' : 'Outlet dan seluruh data tenant, termasuk riwayat absensi serta foto selfie, dihapus permanen. Akun Owner, akun anggota/kasir, dan outlet lain tidak ikut dihapus; anggota tanpa outlet lain kehilangan akses POS sampai ditambahkan ke outlet aktif.' }}
            </p>
          </div>
        </div>

        <div v-if="lifecycleImpactLoading" class="rounded-xl border border-border p-4 text-sm text-ink-muted" role="status">Memuat jumlah data terdampak…</div>
        <div v-else-if="lifecycleImpactError" class="space-y-3 rounded-xl border border-danger/40 bg-danger/10 p-4">
          <p class="text-sm text-danger" role="alert">{{ lifecycleImpactError }}</p>
          <Button type="button" variant="outline" @click="openLifecycleAction(activeLifecycleAction!)">Muat ulang</Button>
        </div>
        <form v-else-if="lifecycleImpact && activeLifecycleForm" class="mt-4 space-y-3" @submit.prevent="submitActiveLifecycleAction">
          <p class="rounded-xl border border-warning/40 bg-warning/10 p-3 text-xs text-ink">{{ lifecycleImpact.warning }} {{ lifecycleImpact.backup_warning }}</p>
          <div class="max-h-36 overflow-y-auto rounded-xl border border-border p-3">
            <p class="mb-2 text-xs font-semibold text-ink">Jumlah data saat ini</p>
            <ul class="grid grid-cols-2 gap-x-4 gap-y-1 text-xs text-ink-muted sm:grid-cols-3">
              <li v-for="[label, count] in lifecycleImpactRows" :key="label">{{ label }}: {{ count.toLocaleString('id-ID') }}</li>
            </ul>
          </div>

          <FormField label="Ketik nama outlet persis" :error="activeLifecycleForm.errors.confirmation_name" required>
            <Input v-model.trim="activeLifecycleForm.confirmation_name" autocomplete="off" :invalid="!!activeLifecycleForm.errors.confirmation_name" />
          </FormField>
          <FormField label="Ketik frasa konfirmasi" :hint="`Ketik persis: ${activeActionPhrase}`" :error="activeLifecycleForm.errors.confirmation_phrase" required>
            <Input v-model.trim="activeLifecycleForm.confirmation_phrase" autocomplete="off" :invalid="!!activeLifecycleForm.errors.confirmation_phrase" />
          </FormField>
          <FormField label="Password Owner saat ini" :error="activeLifecycleForm.errors.password" required>
            <Input v-model="activeLifecycleForm.password" type="password" autocomplete="current-password" :invalid="!!activeLifecycleForm.errors.password" />
          </FormField>
          <FormField label="Alasan tindakan" :error="activeLifecycleForm.errors.reason" hint="Minimal 10 karakter; dicatat pada audit. " required>
            <textarea v-model.trim="activeLifecycleForm.reason" rows="2" class="w-full rounded-xl border border-border-strong bg-surface-raised p-3 text-sm text-ink focus:border-brand focus:outline-none" />
          </FormField>
          <FormField label="Referensi backup eksternal" :error="activeLifecycleForm.errors.backup_reference" hint="Contoh: tiket backup atau nama berkas backup; minimal 8 karakter." required>
            <Input v-model.trim="activeLifecycleForm.backup_reference" autocomplete="off" :invalid="!!activeLifecycleForm.errors.backup_reference" />
          </FormField>
          <label class="flex items-start gap-2 rounded-xl border border-danger/30 p-3 text-xs text-ink">
            <input v-model="activeLifecycleForm.acknowledge_irreversible" type="checkbox" class="mt-0.5 size-4 accent-red-600" />
            <span>Saya memahami riwayat absensi dan foto selfie ikut terhapus untuk tindakan ini, sudah memastikan sinkronisasi perangkat dan memiliki backup di luar sistem.</span>
          </label>
          <div class="flex flex-wrap justify-end gap-2 pt-1">
            <Button type="button" variant="ghost" :disabled="activeActionIsProcessing" @click="closeLifecycleAction">Batal</Button>
            <Button type="submit" variant="danger" :disabled="!activeActionCanSubmit || activeActionIsProcessing">
              {{ activeActionIsProcessing ? 'Memproses…' : activeActionSubmitLabel }}
            </Button>
          </div>
        </form>
      </section>
    </div>
  </AppLayout>
</template>
