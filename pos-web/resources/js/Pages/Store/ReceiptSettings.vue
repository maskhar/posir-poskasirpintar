<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import { ImageUp, Info, ReceiptText, Store as StoreIcon, Trash2 } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import Button from '@/Components/ui/Button.vue'
import Card from '@/Components/ui/Card.vue'
import FormField from '@/Components/ui/FormField.vue'
import type { SharedProps } from '@/types'

interface ReceiptSettings {
  show_store_address: boolean
  show_store_name: boolean
  show_store_phone: boolean
  show_cashier_name: boolean
  show_customer_name: boolean
  show_payment_method: boolean
  show_discount: boolean
  show_tax: boolean
  compact: boolean
  one_line: boolean
  header_text: string
  footer_text: string
}

const props = defineProps<{
  store: { id: number; name: string }
  receipt_settings: ReceiptSettings
  qris_payload: string | null
  qris_image_url: string | null
  receipt_logo_url: string | null
}>()

const page = usePage<SharedProps>()
const canUpdate = computed(() => page.props.auth.current_store?.role === 'owner')
const saveSuccess = ref<string | null>(null)
const saveError = ref<string | null>(null)
const imagePreview = ref<string | null>(props.qris_image_url)
let objectUrl: string | null = null
const logoPreview = ref<string | null>(props.receipt_logo_url)
let logoObjectUrl: string | null = null

const form = useForm({
  receipt_settings: { ...props.receipt_settings },
  qris_payload: props.qris_payload ?? '',
  qris_image: null as File | null,
  remove_qris_image: false,
  receipt_logo: null as File | null,
  remove_receipt_logo: false,
})

const DISPLAY_OPTIONS: Array<{ key: keyof ReceiptSettings; label: string; help: string }> = [
  { key: 'show_store_address', label: 'Alamat outlet', help: 'Tampilkan alamat usaha di bagian atas struk.' },
  { key: 'show_store_name', label: 'Nama outlet', help: 'Tampilkan nama outlet di struk.' },
  { key: 'show_store_phone', label: 'Nomor telepon outlet', help: 'Tampilkan nomor kontak outlet.' },
  { key: 'show_cashier_name', label: 'Nama kasir', help: 'Catat kasir yang melayani transaksi.' },
  { key: 'show_customer_name', label: 'Nama pemesan', help: 'Tampilkan nama pelanggan jika diisi saat transaksi.' },
  { key: 'show_payment_method', label: 'Metode pembayaran', help: 'Tampilkan tunai, QRIS, transfer, EDC, atau campuran.' },
  { key: 'show_discount', label: 'Diskon', help: 'Tampilkan rincian diskon transaksi.' },
  { key: 'show_tax', label: 'Pajak', help: 'Tampilkan rincian pajak transaksi.' },
  { key: 'compact', label: 'Struk ringkas', help: 'Gunakan susunan lebih padat untuk mengurangi panjang struk.' },
  { key: 'one_line', label: 'Item satu baris', help: 'Tampilkan nama, jumlah, dan subtotal item dalam satu baris bila muat.' },
]

function selectImage(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0] ?? null
  form.qris_image = file
  form.remove_qris_image = false
  if (objectUrl) URL.revokeObjectURL(objectUrl)
  objectUrl = file ? URL.createObjectURL(file) : null
  imagePreview.value = objectUrl ?? props.qris_image_url
}

function removeImage() {
  form.qris_image = null
  form.remove_qris_image = true
  imagePreview.value = null
  if (objectUrl) URL.revokeObjectURL(objectUrl)
  objectUrl = null
}

function selectReceiptLogo(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0] ?? null
  form.receipt_logo = file
  form.remove_receipt_logo = false
  if (logoObjectUrl) URL.revokeObjectURL(logoObjectUrl)
  logoObjectUrl = file ? URL.createObjectURL(file) : null
  logoPreview.value = logoObjectUrl ?? props.receipt_logo_url
}

function removeReceiptLogo() {
  form.receipt_logo = null
  form.remove_receipt_logo = true
  logoPreview.value = null
  if (logoObjectUrl) URL.revokeObjectURL(logoObjectUrl)
  logoObjectUrl = null
}

function submit() {
  saveSuccess.value = null
  saveError.value = null

  form.post(route('store.receipt-settings.update'), {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => {
      saveSuccess.value = 'Setelan struk dan QRIS berhasil disimpan untuk outlet ini.'
      form.qris_image = null
      form.remove_qris_image = false
      imagePreview.value = props.qris_image_url
      form.receipt_logo = null
      form.remove_receipt_logo = false
      logoPreview.value = props.receipt_logo_url
    },
    onError: (errors) => {
      if (Object.keys(errors).length === 0) {
        saveError.value = 'Setelan belum tersimpan. Periksa kembali data lalu coba lagi.'
      }
    },
    onHttpException: () => {
      saveError.value = 'Server menolak penyimpanan. Data pada formulir tetap dipertahankan; coba lagi atau hubungi administrator.'
      return false
    },
    onNetworkError: () => {
      saveError.value = 'Koneksi terputus sebelum penyimpanan terkonfirmasi. Data pada formulir tetap dipertahankan; periksa koneksi lalu coba lagi.'
      return false
    },
  })
}

onBeforeUnmount(() => {
  if (objectUrl) URL.revokeObjectURL(objectUrl)
  if (logoObjectUrl) URL.revokeObjectURL(logoObjectUrl)
})
</script>

<template>
  <AppLayout title="Atur struk & QRIS" :subtitle="`Konfigurasi tersimpan untuk ${store.name}`">
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-border bg-surface-raised p-4">
      <div class="flex items-start gap-3">
        <StoreIcon class="mt-0.5 size-5 text-brand" aria-hidden="true" />
        <div>
          <p class="text-sm font-semibold text-ink">Outlet aktif: {{ store.name }}</p>
          <p class="mt-1 text-xs text-ink-muted">Pengaturan struk dan QRIS ini mengikuti outlet aktif saat sinkronisasi.</p>
        </div>
      </div>
      <Button as="link" :href="route('stores.select')" variant="outline" class="min-h-11">Pindah outlet</Button>
    </div>

    <form class="grid gap-5 xl:grid-cols-[minmax(0,1fr)_22rem]" @submit.prevent="submit">
      <div v-if="saveSuccess" role="status" class="xl:col-span-2 rounded-xl border border-success/30 bg-success/10 p-3 text-sm text-success">
        {{ saveSuccess }}
      </div>
      <div v-if="saveError" role="alert" class="xl:col-span-2 rounded-xl border border-danger/30 bg-danger-soft p-3 text-sm text-danger">
        {{ saveError }}
      </div>
      <div v-if="Object.keys(form.errors).length" role="alert" class="xl:col-span-2 rounded-xl border border-danger/30 bg-danger-soft p-3 text-sm text-danger">
        Penyimpanan gagal. Perbaiki kolom yang ditandai; isian lain tetap tersimpan di formulir.
      </div>
      <div class="space-y-5">
        <Card title="Informasi yang dicetak" description="Atur informasi yang muncul pada struk setiap transaksi di outlet ini.">
          <fieldset class="grid gap-4 sm:grid-cols-2" :disabled="!canUpdate">
            <label v-for="option in DISPLAY_OPTIONS" :key="option.key" class="flex min-h-14 items-start gap-3 rounded-xl border border-border p-3">
              <input v-model="form.receipt_settings[option.key]" type="checkbox" class="mt-0.5 size-4 shrink-0 accent-brand" />
              <span>
                <span class="block text-sm font-medium text-ink">{{ option.label }}</span>
                <span class="mt-0.5 block text-xs leading-5 text-ink-muted">{{ option.help }}</span>
              </span>
            </label>
          </fieldset>

          <div class="mt-5 grid gap-4 sm:grid-cols-2">
            <FormField label="Teks header" hint="Opsional, maksimal 500 karakter." :error="form.errors['receipt_settings.header_text']">
              <textarea v-model="form.receipt_settings.header_text" maxlength="500" rows="3" :disabled="!canUpdate"
                class="w-full rounded-xl border border-border-strong bg-surface-raised p-3 text-sm text-ink focus:border-brand focus:outline-none disabled:opacity-60"
                placeholder="Contoh: Terima kasih sudah berbelanja" />
            </FormField>
            <FormField label="Teks footer" hint="Opsional, maksimal 1000 karakter." :error="form.errors['receipt_settings.footer_text']">
              <textarea v-model="form.receipt_settings.footer_text" maxlength="1000" rows="3" :disabled="!canUpdate"
                class="w-full rounded-xl border border-border-strong bg-surface-raised p-3 text-sm text-ink focus:border-brand focus:outline-none disabled:opacity-60"
                placeholder="Contoh: Simpan struk ini sebagai bukti pembelian" />
            </FormField>
          </div>
        </Card>

        <Card title="Logo struk" description="Logo ini mengikuti outlet ke perangkat yang tersinkron. Berbeda dari gambar QRIS.">
          <div class="grid gap-5 md:grid-cols-[minmax(0,1fr)_15rem]">
            <div class="space-y-4">
              <FormField label="Unggah logo" hint="PNG, JPG, atau WebP. Maksimal 1 MB.">
                <input type="file" accept="image/png,image/jpeg,image/webp" :disabled="!canUpdate"
                  class="block min-h-11 w-full rounded-xl border border-border-strong bg-surface-raised p-2 text-sm text-ink file:mr-3 file:rounded-lg file:border-0 file:bg-brand-soft file:px-3 file:py-2 file:font-medium file:text-brand disabled:opacity-60"
                  @change="selectReceiptLogo" />
                <span v-if="form.errors.receipt_logo" role="alert" class="mt-1 block text-xs text-danger">{{ form.errors.receipt_logo }}</span>
              </FormField>
              <Button v-if="logoPreview && canUpdate" type="button" variant="outline" size="sm" @click="removeReceiptLogo">
                <Trash2 class="size-4" aria-hidden="true" /> Hapus logo struk
              </Button>
            </div>
            <div class="rounded-2xl border border-border bg-surface-sunken p-3">
              <div class="flex aspect-video items-center justify-center overflow-hidden rounded-xl bg-white p-3">
                <img v-if="logoPreview" :src="logoPreview" alt="Pratinjau logo struk outlet" class="size-full object-contain" />
                <div v-else class="text-center text-sm text-ink-muted">
                  <ImageUp class="mx-auto mb-2 size-6" aria-hidden="true" />
                  Belum ada logo struk
                </div>
              </div>
              <p class="mt-2 text-center text-xs text-ink-subtle">Pratinjau logo di struk</p>
            </div>
          </div>
        </Card>

        <Card title="QRIS statis outlet" description="QRIS yang tampil di kasir harus cocok dengan outlet aktif. Ini bukan QRIS dinamis.">
          <div class="grid gap-5 md:grid-cols-[minmax(0,1fr)_15rem]">
            <div class="space-y-4">
              <FormField label="Payload QRIS" hint="Opsional. Data QRIS statis tersimpan khusus outlet ini." :error="form.errors.qris_payload">
                <textarea v-model="form.qris_payload" rows="4" maxlength="4096" :disabled="!canUpdate"
                  class="w-full rounded-xl border border-border-strong bg-surface-raised p-3 font-mono text-xs text-ink focus:border-brand focus:outline-none disabled:opacity-60"
                  placeholder="Tempel payload QRIS statis jika tersedia" />
              </FormField>
              <FormField label="Gambar QRIS" hint="PNG, JPG, atau WebP. Gambar ini disimpan pada storage dan dibagikan ke perangkat outlet.">
                <input type="file" accept="image/png,image/jpeg,image/webp" :disabled="!canUpdate"
                  class="block min-h-11 w-full rounded-xl border border-border-strong bg-surface-raised p-2 text-sm text-ink file:mr-3 file:rounded-lg file:border-0 file:bg-brand-soft file:px-3 file:py-2 file:font-medium file:text-brand disabled:opacity-60"
                  @change="selectImage" />
                <span v-if="form.errors.qris_image" role="alert" class="mt-1 block text-xs text-danger">{{ form.errors.qris_image }}</span>
              </FormField>
              <Button v-if="imagePreview && canUpdate" type="button" variant="outline" size="sm" @click="removeImage">
                <Trash2 class="size-4" aria-hidden="true" /> Hapus gambar QRIS
              </Button>
            </div>

            <div class="rounded-2xl border border-border bg-surface-sunken p-3">
              <div class="flex aspect-square items-center justify-center overflow-hidden rounded-xl bg-white">
                <img v-if="imagePreview" :src="imagePreview" alt="Pratinjau QRIS statis outlet" class="size-full object-contain" />
                <div v-else class="px-5 text-center text-sm text-ink-muted">
                  <ImageUp class="mx-auto mb-2 size-6" aria-hidden="true" />
                  Belum ada gambar QRIS
                </div>
              </div>
              <p class="mt-2 text-center text-xs text-ink-subtle">Pratinjau QRIS outlet</p>
            </div>
          </div>
        </Card>
      </div>

      <aside class="space-y-4">
        <section class="rounded-2xl border border-brand/20 bg-brand-soft p-5">
          <ReceiptText class="size-6 text-brand" aria-hidden="true" />
          <h2 class="mt-3 text-sm font-semibold text-ink">Sinkronisasi lintas perangkat</h2>
          <p class="mt-2 text-sm leading-6 text-ink-muted">Isi struk dan QRIS disimpan per outlet, lalu disinkronkan ke APK dan dashboard. Lebar kertas, pairing Bluetooth/USB, dan nama printer tetap khusus perangkat.</p>
        </section>
        <section class="rounded-2xl border border-border bg-surface-raised p-4">
          <div class="flex gap-2 text-sm font-semibold text-ink"><Info class="size-4 shrink-0 text-ink-muted" aria-hidden="true" /> Periksa sebelum menyimpan</div>
          <ul class="mt-3 list-inside list-disc space-y-2 text-xs leading-5 text-ink-muted">
            <li>Pastikan QRIS cocok dengan rekening outlet ini.</li>
            <li>Gunakan hanya QRIS statis. QRIS dinamis belum terhubung.</li>
            <li>Sesudah pindah outlet, pastikan perangkat sudah sinkron.</li>
          </ul>
        </section>
        <div v-if="!canUpdate" role="status" class="rounded-xl border border-border bg-surface-raised p-3 text-sm text-ink-muted">
          Hanya Owner outlet yang dapat mengubah setelan ini.
        </div>
        <Button v-if="canUpdate" type="submit" class="min-h-11 w-full" :disabled="form.processing">
          {{ form.processing ? 'Menyimpan…' : 'Simpan setelan outlet' }}
        </Button>
      </aside>
    </form>
  </AppLayout>
</template>
