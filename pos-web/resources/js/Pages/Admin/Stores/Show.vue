<script setup lang="ts">
import { computed, ref } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { ArrowLeft, Archive, Image, Package, ReceiptText, Store as StoreIcon, ArrowRightLeft, AlertTriangle, RotateCcw, Trash2 } from '@lucide/vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Card from '@/Components/ui/Card.vue'
import Badge from '@/Components/ui/Badge.vue'
import Button from '@/Components/ui/Button.vue'
import DataTable from '@/Components/ui/DataTable.vue'
import EmptyState from '@/Components/ui/EmptyState.vue'
import FormField from '@/Components/ui/FormField.vue'
import Input from '@/Components/ui/Input.vue'
import Pagination from '@/Components/ui/Pagination.vue'
import StatTile from '@/Components/StatTile.vue'
import { formatDateTime, formatIsoDate, formatIsoDateTime, formatNumber, formatRupiah } from '@/lib/utils'
import type { Paginated } from '@/types'

interface Member { id: number; name: string; email: string; role: string | null; is_superadmin: boolean; is_active: boolean }
interface ProductRow { id: string; name: string; sku: string | null; barcode: string | null; price: number; stock: number; track_stock: boolean; active: boolean; image_path: string | null; image_url: string | null }
interface SaleRow { id: string; number: string; total: number; status: string; payment_method: string; sold_at: number }
interface MediaRow { id: string; mime: string; width: number | null; height: number | null; bytes: number | null; remote_url: string | null; updated_at: number }
interface CategoryRow { id: string; name: string; sort_order: number; color: string | null }
interface LifecycleImpact {
  store_id: number
  store_name: string
  archived: boolean
  replacement_store_id: number | null
  counts: {
    products: number
    categories: number
    sales: number
    sale_items: number
    cashier_sessions: number
    cashflow_categories: number
    cashflow_entries: number
    media: number
    cashier_sale_stock_movements: number
    cashier_stock_conflicts: number
    sync_accepted_envelopes: number
    sale_payment_evidence: number
  }
  members: number
  public_images: { files: number; bytes: number }
  private_payment_evidence: { files: number; bytes: number }
  import_previews: { files: number; bytes: number }
  warning: string
  backup_warning: string
}

const props = defineProps<{
  store: { id: number; name: string; owner: { id: number; name: string; email: string } | null; created_at: string | null; archived_at: string | null; replacement_store_id: number | null }
  kpi: { products: number; orders: number; revenue: number; cashflow_entries: number; media: number; members: number }
  last_activity: string | null
  members: Member[]
  eligible_owners: Array<{ id: number; name: string; email: string }>
  recent_sales: SaleRow[]
  sales: Paginated<SaleRow>
  products: Paginated<ProductRow>
  categories: CategoryRow[]
  media: Paginated<MediaRow>
  destructive_actions_enabled: boolean
}>()

const isArchived = computed(() => Boolean(props.store.archived_at))
const archiveOpen = ref(false)
const freshOpen = ref(false)
const archiveForm = useForm({ confirmation: '' })
const freshForm = useForm({ name: '', member_ids: [] as number[] })
const transferForm = useForm({ owner_user_id: '' as string | number })
const hardResetOpen = ref(false)
const permanentDeleteOpen = ref(false)
const lifecycleImpact = ref<LifecycleImpact | null>(null)
const lifecycleImpactRows = computed(() => lifecycleImpact.value ? [
  ['Produk', lifecycleImpact.value.counts.products],
  ['Kategori', lifecycleImpact.value.counts.categories],
  ['Transaksi', lifecycleImpact.value.counts.sales],
  ['Item transaksi', lifecycleImpact.value.counts.sale_items],
  ['Sesi kasir', lifecycleImpact.value.counts.cashier_sessions],
  ['Kategori arus kas', lifecycleImpact.value.counts.cashflow_categories],
  ['Catatan arus kas', lifecycleImpact.value.counts.cashflow_entries],
  ['Catatan media', lifecycleImpact.value.counts.media],
  ['Mutasi stok dan konflik', lifecycleImpact.value.counts.cashier_sale_stock_movements + lifecycleImpact.value.counts.cashier_stock_conflicts],
  ['Catatan sinkronisasi', lifecycleImpact.value.counts.sync_accepted_envelopes],
  ['Gambar katalog', `${lifecycleImpact.value.public_images.files} file · ${formatNumber(lifecycleImpact.value.public_images.bytes)} byte`],
  ['Bukti pembayaran privat', `${lifecycleImpact.value.private_payment_evidence.files} file · ${formatNumber(lifecycleImpact.value.private_payment_evidence.bytes)} byte`],
  ['File pratinjau impor', `${lifecycleImpact.value.import_previews.files} file · ${formatNumber(lifecycleImpact.value.import_previews.bytes)} byte`],
  ['Anggota toko', lifecycleImpact.value.members],
] : [])
const impactLoading = ref(false)
const impactError = ref('')
const hardResetForm = useForm({ confirmation_name: '', confirmation_phrase: '', password: '', reason: '', backup_reference: '', acknowledge_irreversible: false })
const permanentDeleteForm = useForm({ confirmation_name: '', confirmation_phrase: '', password: '', reason: '', backup_reference: '', acknowledge_irreversible: false })
const ROLE_LABELS: Record<string, string> = { owner: 'Pemilik', admin: 'Admin', cashier: 'Kasir', employee: 'Pegawai' }
const METHOD_LABELS: Record<string, string> = { cash: 'Tunai', qris: 'QRIS', transfer: 'Transfer', card: 'Kartu', mixed: 'Campuran' }
const SALE_COLUMNS = [
  { key: 'number', label: 'Nomor' }, { key: 'sold_at', label: 'Waktu', hideOnMobile: true },
  { key: 'payment_method', label: 'Metode', hideOnMobile: true }, { key: 'status', label: 'Status' },
  { key: 'total', label: 'Total', align: 'right' as const },
]

function archiveStore() {
  archiveForm.confirmation = 'ARSIPKAN'
  archiveForm.post(route('admin.stores.archive', props.store.id), { preserveScroll: true, onSuccess: () => { archiveOpen.value = false } })
}
function createFreshStore() {
  freshForm.post(route('admin.stores.fresh', props.store.id), { preserveScroll: true, onSuccess: () => { freshOpen.value = false; freshForm.reset() } })
}
function transferOwner() {
  if (!transferForm.owner_user_id) return
  const target = props.eligible_owners.find((user) => user.id === Number(transferForm.owner_user_id))
  if (!target || !window.confirm(`Alihkan kepemilikan ${props.store.name} kepada ${target.name}? Riwayat bisnis tetap utuh. Pemilik lama kehilangan akses ke toko ini.`)) return
  transferForm.post(route('admin.stores.transfer-owner', props.store.id), { preserveScroll: true, onSuccess: () => { transferForm.reset() } })
}
function revokeMember(member: Member) {
  if (member.role !== 'cashier' || !window.confirm(`Cabut akses Kasir ${member.name} dari toko ini? Akses toko lain tetap.`)) return
  router.post(route('admin.stores.members.revoke', [props.store.id, member.id]), {}, { preserveScroll: true })
}
function imageUrl(media: MediaRow): string | null { return media.remote_url }
async function openLifecycleAction(action: 'reset' | 'delete') {
  hardResetOpen.value = action === 'reset'
  permanentDeleteOpen.value = action === 'delete'
  impactError.value = ''
  lifecycleImpact.value = null
  hardResetForm.reset()
  permanentDeleteForm.reset()
  impactLoading.value = true
  try {
    const response = await fetch(route('admin.stores.lifecycle-impact', props.store.id), {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
    })
    if (!response.ok) throw new Error('Ringkasan data toko gagal dimuat. Tutup lalu coba lagi.')
    lifecycleImpact.value = await response.json()
  } catch (error) {
    impactError.value = error instanceof Error ? error.message : 'Ringkasan data toko gagal dimuat.'
  } finally {
    impactLoading.value = false
  }
}
function submitHardReset() {
  hardResetForm.post(route('admin.stores.hard-reset', props.store.id), {
    preserveScroll: true,
    onSuccess: () => { hardResetOpen.value = false; hardResetForm.reset() },
  })
}
function submitPermanentDelete() {
  permanentDeleteForm.delete(route('admin.stores.delete-permanent', props.store.id), {
    preserveScroll: true,
    onSuccess: () => { permanentDeleteOpen.value = false; permanentDeleteForm.reset() },
  })
}
function closeLifecycleAction() {
  if (hardResetForm.processing || permanentDeleteForm.processing) return
  hardResetOpen.value = false
  permanentDeleteOpen.value = false
  impactError.value = ''
  hardResetForm.reset()
  permanentDeleteForm.reset()
}
</script>

<template>
  <AdminLayout :title="store.name" :subtitle="`Terdaftar ${formatIsoDate(store.created_at)} · ${store.owner?.name ?? 'Owner tidak ditemukan'}`">
    <template #actions>
      <Link :href="route('admin.stores.index')" class="inline-flex h-10 items-center gap-2 rounded-xl border border-border-strong bg-surface-raised px-3 text-sm text-ink"><ArrowLeft class="size-4" aria-hidden="true" />Kembali</Link>
    </template>

    <div class="space-y-6">
      <section v-if="isArchived" class="flex flex-col gap-3 rounded-2xl border border-warning/40 bg-warning/10 p-4 sm:flex-row sm:items-center sm:justify-between" role="status">
        <div><p class="font-semibold text-ink">Toko diarsipkan</p><p class="text-sm text-ink-muted">{{ formatIsoDateTime(store.archived_at) }} · Data tetap tersedia hanya untuk audit.</p></div>
        <Link v-if="store.replacement_store_id" :href="route('admin.stores.show', store.replacement_store_id)" class="text-sm font-semibold text-brand hover:underline">Buka toko pengganti #{{ store.replacement_store_id }}</Link>
        <Button v-else variant="outline" @click="freshOpen = !freshOpen"><StoreIcon class="size-4" aria-hidden="true" /> Buat toko kosong</Button>
      </section>
      <section v-else class="flex flex-wrap items-center gap-2 rounded-2xl border border-border bg-surface-raised p-4">
        <span class="mr-auto text-sm text-ink-muted">Toko aktif · Aktivitas terakhir {{ formatIsoDateTime(last_activity) }}</span>
        <Button variant="outline" @click="archiveOpen = !archiveOpen"><Archive class="size-4" aria-hidden="true" /> Arsipkan toko</Button>
      </section>

      <Card title="Tindakan permanen" description="Aksi berikut menghapus data bisnis dan tidak dapat dibatalkan.">
        <div class="space-y-4">
          <p class="flex items-start gap-2 text-sm text-ink-muted"><AlertTriangle class="mt-0.5 size-4 shrink-0 text-danger" aria-hidden="true" />Reset membuat ID toko baru untuk mencegah antrean APK lama masuk kembali. Hapus permanen menghapus data bisnis toko dan gambar milik toko saja. Akun pengguna, foto profil pengguna, toko lain, dan backup tetap ada.</p>
          <p v-if="!destructive_actions_enabled" class="rounded-xl border border-warning/40 bg-warning/10 p-3 text-sm text-ink" role="status">Fitur belum diaktifkan. Backup database, storage, dan APP_KEY harus diverifikasi serta pemulihannya diuji; setelah itu operator dapat mengaktifkan `STORE_DESTRUCTIVE_ACTIONS_ENABLED=true` pada environment Docker.</p>
          <div class="flex flex-wrap gap-2">
            <Button v-if="!isArchived" variant="danger" :disabled="!destructive_actions_enabled" @click="openLifecycleAction('reset')"><RotateCcw class="size-4" aria-hidden="true" />Hard reset toko</Button>
            <Button variant="danger" :disabled="!destructive_actions_enabled" @click="openLifecycleAction('delete')"><Trash2 class="size-4" aria-hidden="true" />Hapus permanen</Button>
          </div>
          <p v-if="impactError" role="alert" class="text-sm text-danger">{{ impactError }}</p>
        </div>
      </Card>

      <Card v-if="hardResetOpen || permanentDeleteOpen" :title="hardResetOpen ? 'Hard reset toko' : 'Hapus toko permanen'" description="Tindakan tidak dapat dibatalkan. Pastikan backup eksternal telah dibuat dan diverifikasi.">
        <div v-if="impactLoading" class="text-sm text-ink-muted" role="status">Memuat ringkasan data…</div>
        <div v-else-if="lifecycleImpact" class="space-y-4">
          <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-4" aria-label="Ringkasan data yang akan dihapus">
            <p v-for="[label, value] in lifecycleImpactRows" :key="label" class="rounded-xl border border-border bg-surface-raised p-3 text-sm"><span class="block text-xs text-ink-muted">{{ label }}</span><strong class="tabular-nums">{{ value }}</strong></p>
          </div>
          <p v-if="lifecycleImpact.warning" class="text-sm text-ink-muted" role="note">{{ lifecycleImpact.warning }}</p>
          <p v-if="lifecycleImpact.backup_warning" class="text-sm text-ink-muted" role="note">{{ lifecycleImpact.backup_warning }}</p>
          <p class="text-sm text-ink-muted" role="note">Berkas pratinjau impor lama tanpa ID toko tidak masuk hitungan; file itu dibersihkan setelah berumur 24 jam saat pratinjau impor berikutnya dibuat.</p>
          <p class="rounded-xl border border-danger/40 bg-danger/10 p-3 text-sm text-ink" role="alert">{{ hardResetOpen ? 'Reset mengarsipkan ID lama, menghapus data bisnis, gambar katalog, bukti bayar toko, dan file pratinjau impor toko, lalu membuat toko kosong dengan ID baru. Antrean offline pada perangkat lama tidak boleh dipindahkan.' : 'Penghapusan menghapus data database dan file tenant toko ini secara permanen. Akun pengguna, foto profil akun, serta toko lain tetap ada. Salinan pada backup tidak otomatis terhapus.' }}</p>

          <form v-if="hardResetOpen" class="space-y-3" @submit.prevent="submitHardReset">
            <label class="block space-y-1.5"><span class="text-sm font-medium text-ink">Ketik nama toko persis: {{ store.name }}</span><Input v-model="hardResetForm.confirmation_name" autocomplete="off" required :invalid="!!hardResetForm.errors.confirmation_name" /><span v-if="hardResetForm.errors.confirmation_name" class="text-xs text-danger" role="alert">{{ hardResetForm.errors.confirmation_name }}</span></label>
            <label class="block space-y-1.5"><span class="text-sm font-medium text-ink">Ketik RESET {{ store.id }}</span><Input v-model="hardResetForm.confirmation_phrase" autocomplete="off" required :invalid="!!hardResetForm.errors.confirmation_phrase" /><span v-if="hardResetForm.errors.confirmation_phrase" class="text-xs text-danger" role="alert">{{ hardResetForm.errors.confirmation_phrase }}</span></label>
            <label class="block space-y-1.5"><span class="text-sm font-medium text-ink">Password Superadmin saat ini</span><Input v-model="hardResetForm.password" type="password" autocomplete="current-password" required :invalid="!!hardResetForm.errors.password" /><span v-if="hardResetForm.errors.password" class="text-xs text-danger" role="alert">{{ hardResetForm.errors.password }}</span></label>
            <label class="block space-y-1.5"><span class="text-sm font-medium text-ink">Alasan reset</span><textarea v-model="hardResetForm.reason" required minlength="10" maxlength="1000" rows="3" class="min-h-20 w-full rounded-xl border border-border-strong bg-surface-raised p-3 text-sm text-ink focus:border-brand focus:outline-none" /><span v-if="hardResetForm.errors.reason" class="text-xs text-danger" role="alert">{{ hardResetForm.errors.reason }}</span></label>
            <label class="block space-y-1.5"><span class="text-sm font-medium text-ink">Referensi backup eksternal terverifikasi</span><Input v-model="hardResetForm.backup_reference" autocomplete="off" required minlength="8" maxlength="255" placeholder="ID backup / lokasi arsip terverifikasi" :invalid="!!hardResetForm.errors.backup_reference" /><span v-if="hardResetForm.errors.backup_reference" class="text-xs text-danger" role="alert">{{ hardResetForm.errors.backup_reference }}</span></label>
            <label class="flex min-h-11 items-start gap-3 text-sm text-ink"><input v-model="hardResetForm.acknowledge_irreversible" type="checkbox" class="mt-1 size-4 rounded border-border-strong text-danger focus:ring-danger" required /><span>Saya paham data bisnis dan gambar milik toko lama dihapus. Pemilik dan anggota aktif dengan peran toko yang didukung dipertahankan pada ID baru; foto profil akun tetap ada.</span></label>
            <p v-if="hardResetForm.errors.acknowledge_irreversible" role="alert" class="text-sm text-danger">{{ hardResetForm.errors.acknowledge_irreversible }}</p>
            <div class="flex flex-wrap gap-2"><Button type="submit" variant="danger" :disabled="hardResetForm.processing || !destructive_actions_enabled || !lifecycleImpact || hardResetForm.confirmation_name !== store.name || hardResetForm.confirmation_phrase !== `RESET ${store.id}` || !hardResetForm.password || hardResetForm.reason.length < 10 || hardResetForm.backup_reference.length < 8 || !hardResetForm.acknowledge_irreversible">{{ hardResetForm.processing ? 'Mereset…' : 'Reset dan hapus data lama' }}</Button><Button variant="ghost" :disabled="hardResetForm.processing" @click="closeLifecycleAction">Batal</Button></div>
          </form>

          <form v-else class="space-y-3" @submit.prevent="submitPermanentDelete">
            <label class="block space-y-1.5"><span class="text-sm font-medium text-ink">Ketik nama toko persis: {{ store.name }}</span><Input v-model="permanentDeleteForm.confirmation_name" autocomplete="off" required :invalid="!!permanentDeleteForm.errors.confirmation_name" /><span v-if="permanentDeleteForm.errors.confirmation_name" class="text-xs text-danger" role="alert">{{ permanentDeleteForm.errors.confirmation_name }}</span></label>
            <label class="block space-y-1.5"><span class="text-sm font-medium text-ink">Ketik HAPUS {{ store.id }}</span><Input v-model="permanentDeleteForm.confirmation_phrase" autocomplete="off" required :invalid="!!permanentDeleteForm.errors.confirmation_phrase" /><span v-if="permanentDeleteForm.errors.confirmation_phrase" class="text-xs text-danger" role="alert">{{ permanentDeleteForm.errors.confirmation_phrase }}</span></label>
            <label class="block space-y-1.5"><span class="text-sm font-medium text-ink">Password Superadmin saat ini</span><Input v-model="permanentDeleteForm.password" type="password" autocomplete="current-password" required :invalid="!!permanentDeleteForm.errors.password" /><span v-if="permanentDeleteForm.errors.password" class="text-xs text-danger" role="alert">{{ permanentDeleteForm.errors.password }}</span></label>
            <label class="block space-y-1.5"><span class="text-sm font-medium text-ink">Alasan penghapusan</span><textarea v-model="permanentDeleteForm.reason" required minlength="10" maxlength="1000" rows="3" class="min-h-20 w-full rounded-xl border border-border-strong bg-surface-raised p-3 text-sm text-ink focus:border-brand focus:outline-none" /><span v-if="permanentDeleteForm.errors.reason" class="text-xs text-danger" role="alert">{{ permanentDeleteForm.errors.reason }}</span></label>
            <label class="block space-y-1.5"><span class="text-sm font-medium text-ink">Referensi backup eksternal terverifikasi</span><Input v-model="permanentDeleteForm.backup_reference" autocomplete="off" required minlength="8" maxlength="255" placeholder="ID backup / lokasi arsip terverifikasi" :invalid="!!permanentDeleteForm.errors.backup_reference" /><span v-if="permanentDeleteForm.errors.backup_reference" class="text-xs text-danger" role="alert">{{ permanentDeleteForm.errors.backup_reference }}</span></label>
            <label class="flex min-h-11 items-start gap-3 text-sm text-ink"><input v-model="permanentDeleteForm.acknowledge_irreversible" type="checkbox" class="mt-1 size-4 rounded border-border-strong text-danger focus:ring-danger" required /><span>Saya paham toko, transaksi, katalog, bukti pembayaran, dan media tenant ini dihapus. Akun serta data toko lain tidak ikut dihapus.</span></label>
            <p v-if="permanentDeleteForm.errors.acknowledge_irreversible" role="alert" class="text-sm text-danger">{{ permanentDeleteForm.errors.acknowledge_irreversible }}</p>
            <div class="flex flex-wrap gap-2"><Button type="submit" variant="danger" :disabled="permanentDeleteForm.processing || !destructive_actions_enabled || !lifecycleImpact || permanentDeleteForm.confirmation_name !== store.name || permanentDeleteForm.confirmation_phrase !== `HAPUS ${store.id}` || !permanentDeleteForm.password || permanentDeleteForm.reason.length < 10 || permanentDeleteForm.backup_reference.length < 8 || !permanentDeleteForm.acknowledge_irreversible">{{ permanentDeleteForm.processing ? 'Menghapus…' : 'Hapus tenant permanen' }}</Button><Button variant="ghost" :disabled="permanentDeleteForm.processing" @click="closeLifecycleAction">Batal</Button></div>
          </form>
        </div>
        <div v-else class="space-y-3"><p role="alert" class="text-sm text-danger">{{ impactError || 'Ringkasan data belum tersedia.' }}</p><Button variant="outline" @click="openLifecycleAction(hardResetOpen ? 'reset' : 'delete')">Coba lagi</Button><Button variant="ghost" @click="closeLifecycleAction">Tutup</Button></div>
      </Card>

      <Card v-if="freshOpen && isArchived && !store.replacement_store_id" title="Buat toko kosong pengganti" description="ID toko baru; transaksi, produk, stok, dan media tidak disalin. Anggota Kasir dipilih satu per satu.">
        <form class="space-y-4" @submit.prevent="createFreshStore">
          <FormField label="Nama toko baru" for="fresh-store-name" :error="freshForm.errors.name"><Input id="fresh-store-name" v-model="freshForm.name" required maxlength="255" /></FormField>
          <fieldset class="space-y-2"><legend class="text-sm font-medium text-ink">Kasir yang diberi akses (opsional)</legend>
            <label v-for="member in members.filter((item) => item.role === 'cashier' && item.is_active)" :key="member.id" class="flex min-h-11 items-center gap-3 rounded-xl border border-border px-3 text-sm">
              <input v-model="freshForm.member_ids" type="checkbox" :value="member.id" class="size-4 rounded border-border-strong text-brand focus:ring-brand" />{{ member.name }} <span class="text-ink-muted">{{ member.email }}</span>
            </label>
            <p v-if="!members.some((item) => item.role === 'cashier' && item.is_active)" class="text-sm text-ink-muted">Tidak ada Kasir aktif yang bisa dipilih.</p>
          </fieldset>
          <div class="flex gap-2"><Button type="submit" :disabled="freshForm.processing || !freshForm.name">{{ freshForm.processing ? 'Membuat…' : 'Buat toko baru' }}</Button><Button variant="ghost" @click="freshOpen = false">Batal</Button></div>
        </form>
      </Card>

      <Card v-if="archiveOpen && !isArchived" title="Konfirmasi arsip toko" description="Aksi menghentikan akses tenant dan sinkronisasi. Tidak menghapus transaksi, file, atau akun.">
        <p class="mb-3 text-sm text-ink">Periksa bahwa semua perangkat kasir sudah sinkron. Arsip tidak membatalkan transaksi yang sudah diterima.</p>
        <div class="flex gap-2"><Button variant="danger" :disabled="archiveForm.processing" @click="archiveStore">{{ archiveForm.processing ? 'Mengarsipkan…' : 'Konfirmasi dan arsipkan' }}</Button><Button variant="ghost" @click="archiveOpen = false">Batal</Button></div>
      </Card>

      <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-6">
        <StatTile label="Produk" :value="formatNumber(kpi.products)" />
        <StatTile label="Transaksi selesai" :value="formatNumber(kpi.orders)" />
        <StatTile label="Omzet" :value="formatRupiah(kpi.revenue)" />
        <StatTile label="Foto publik" :value="formatNumber(kpi.media)" />
        <StatTile label="Anggota" :value="formatNumber(kpi.members)" />
        <StatTile label="Catatan arus kas" :value="formatNumber(kpi.cashflow_entries)" />
      </div>

      <div class="grid gap-6 xl:grid-cols-2">
        <Card title="Katalog produk" :description="`${formatNumber(products.total)} produk · dibagi per halaman`" flush>
          <EmptyState v-if="!products.data.length" :icon="Package" title="Belum ada produk" description="Katalog toko kosong." />
          <div v-else class="divide-y divide-border">
            <article v-for="product in products.data" :key="product.id" class="flex items-center gap-3 px-4 py-3">
              <img v-if="product.image_url" :src="product.image_url" :alt="`Foto ${product.name}`" width="48" height="48" loading="lazy" class="size-12 shrink-0 rounded-xl border border-border object-cover" />
              <div v-else class="grid size-12 shrink-0 place-items-center rounded-xl bg-surface-sunken text-ink-subtle"><Package class="size-5" aria-hidden="true" /></div>
              <div class="min-w-0 flex-1"><p class="truncate text-sm font-medium text-ink">{{ product.name }}</p><p class="truncate text-xs text-ink-muted">{{ product.sku || product.barcode || 'Tanpa SKU/barcode' }} · {{ product.track_stock ? `Stok ${product.stock}` : 'Stok tidak dilacak' }}</p></div>
              <div class="text-right"><p class="text-sm font-semibold tabular-nums">{{ formatRupiah(product.price) }}</p><Badge :tone="product.active ? 'success' : 'neutral'">{{ product.active ? 'Aktif' : 'Nonaktif' }}</Badge></div>
            </article>
          </div>
          <Pagination :meta="products" />
        </Card>

        <Card title="Galeri media publik" :description="`${formatNumber(media.total)} file gambar katalog · bukti pembayaran privat tidak ditampilkan`" flush>
          <EmptyState v-if="!media.data.length" :icon="Image" title="Belum ada foto" description="Media produk toko akan tampil di sini setelah tersinkron." />
          <div v-else class="grid grid-cols-2 gap-3 p-4 sm:grid-cols-3">
            <a v-for="item in media.data" :key="item.id" :href="imageUrl(item) || undefined" target="_blank" rel="noreferrer" class="group overflow-hidden rounded-xl border border-border bg-surface-sunken" :class="item.remote_url ? 'cursor-zoom-in' : 'pointer-events-none'">
              <img v-if="item.remote_url" :src="item.remote_url" :alt="`Media katalog ${item.id}`" width="240" height="160" loading="lazy" class="aspect-[3/2] w-full object-cover transition group-hover:scale-[1.02]" />
              <div v-else class="grid aspect-[3/2] place-items-center text-xs text-ink-muted">Foto belum tersimpan di storage publik</div>
              <p class="truncate px-2 py-1.5 text-xs text-ink-muted">{{ item.mime }} · {{ item.width ?? '—' }} × {{ item.height ?? '—' }}</p>
            </a>
          </div>
          <Pagination :meta="media" />
          <div v-if="categories.length" class="border-t border-border px-4 py-3"><p class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-muted">Kategori</p><div class="flex flex-wrap gap-2"><Badge v-for="category in categories" :key="category.id" tone="neutral">{{ category.name }}</Badge></div></div>
        </Card>
      </div>

      <div class="grid gap-6 xl:grid-cols-5">
        <Card title="Owner dan anggota" description="Akses anggota berlaku untuk toko ini saja." flush class="xl:col-span-2">
          <ul class="divide-y divide-border">
            <li v-for="member in members" :key="member.id" class="flex items-center gap-3 px-4 py-3">
              <div class="min-w-0 flex-1"><p class="truncate text-sm font-medium text-ink">{{ member.name }}</p><p class="truncate text-xs text-ink-muted">{{ member.email }}</p></div>
              <Badge :tone="member.role === 'owner' ? 'success' : 'neutral'">{{ ROLE_LABELS[member.role ?? ''] ?? member.role ?? 'Tanpa peran' }}</Badge>
              <Button v-if="member.role === 'cashier'" variant="ghost" size="sm" :disabled="isArchived" @click="revokeMember(member)">Cabut akses</Button>
            </li>
            <li v-if="!members.length" class="px-4 py-6 text-center text-sm text-ink-muted">Toko ini belum punya anggota.</li>
          </ul>
          <form v-if="!isArchived && eligible_owners.length" class="flex flex-col gap-2 border-t border-border p-4 sm:flex-row" @submit.prevent="transferOwner">
            <label for="transfer-owner" class="sr-only">Pilih Owner baru</label>
            <select id="transfer-owner" v-model="transferForm.owner_user_id" required class="h-10 min-w-0 flex-1 rounded-xl border border-border-strong bg-surface-raised px-3 text-sm text-ink focus:border-brand focus:outline-none">
              <option value="">Pilih Owner pengganti…</option><option v-for="candidate in eligible_owners" :key="candidate.id" :value="candidate.id">{{ candidate.name }} · {{ candidate.email }}</option>
            </select>
            <Button type="submit" variant="outline" :disabled="transferForm.processing || !transferForm.owner_user_id"><ArrowRightLeft class="size-4" aria-hidden="true" />Alihkan Owner</Button>
          </form>
          <p v-if="transferForm.errors.owner_user_id" class="px-4 pb-3 text-sm text-danger">{{ transferForm.errors.owner_user_id }}</p>
        </Card>

        <Card title="Transaksi" :description="`${formatNumber(sales.total)} catatan transaksi · bukti pembayaran tetap privat`" flush class="xl:col-span-3">
          <EmptyState v-if="!sales.data.length" :icon="ReceiptText" title="Belum ada transaksi" description="Transaksi yang tersinkron akan tercatat di sini." />
          <DataTable v-else :columns="SALE_COLUMNS" :rows="sales.data">
            <template #cell-number="{ row }"><span class="font-medium text-ink">{{ row.number }}</span></template>
            <template #cell-sold_at="{ row }"><span class="text-ink-muted">{{ formatDateTime(row.sold_at) }}</span></template>
            <template #cell-payment_method="{ row }"><span class="text-ink-muted">{{ METHOD_LABELS[row.payment_method] ?? row.payment_method }}</span></template>
            <template #cell-status="{ row }"><Badge :tone="row.status === 'void' ? 'danger' : row.status === 'completed' ? 'success' : 'neutral'">{{ row.status === 'void' ? 'Void' : row.status === 'completed' ? 'Selesai' : 'Terbuka' }}</Badge></template>
            <template #cell-total="{ row }"><span class="font-medium tabular-nums" :class="row.status === 'void' ? 'text-ink-subtle line-through' : 'text-ink'">{{ formatRupiah(row.total) }}</span></template>
          </DataTable>
          <Pagination :meta="sales" />
        </Card>
      </div>
    </div>
  </AdminLayout>
</template>
