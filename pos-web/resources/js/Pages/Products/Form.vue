<script setup lang="ts">
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { ArrowLeft, ImageOff, ScanLine, Upload, X } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import BarcodeScanner from '@/Components/BarcodeScanner.vue'
import Button from '@/Components/ui/Button.vue'
import Card from '@/Components/ui/Card.vue'
import FormField from '@/Components/ui/FormField.vue'
import Input from '@/Components/ui/Input.vue'
import MoneyInput from '@/Components/ui/MoneyInput.vue'
import { formatRupiah } from '@/lib/utils'
import { isScanSupported, toSymbology } from '@/lib/barcode'
import type { Category, Product } from '@/types'

interface ModifierGroupOption { id: string; name: string; price_delta: number }
interface ModifierGroupRow { id: string; name: string; options: ModifierGroupOption[] }
interface ModifierGroupUsage { modifier_group_id: string; required: boolean; min_select: number; max_select: number; sort_order: number }

const props = defineProps<{
  product: Product | null
  categories: Category[]
  modifierGroups: ModifierGroupRow[]
  productModifierGroups: ModifierGroupUsage[]
  requiredModifiersEnabled: boolean
}>()

const editing = computed(() => props.product !== null)

const BARCODE_TYPES = ['EAN13', 'EAN8', 'UPC', 'CODE128', 'CODE39', 'ITF14']

const form = useForm({
  name: props.product?.name ?? '',
  category_id: props.product?.category_id ?? '',
  sku: props.product?.sku ?? '',
  barcode: props.product?.barcode ?? '',
  barcode_type: props.product?.barcode_type ?? 'EAN13',
  price: props.product?.price ?? 0,
  cost: props.product?.cost ?? 0,
  track_stock: Boolean(props.product?.track_stock ?? 0),
  stock: props.product?.stock ?? 0,
  active: Boolean(props.product?.active ?? 1),
  image: null as File | null,
  remove_image: false,
  modifier_group_usages: props.productModifierGroups.map((usage) => ({ ...usage })),
})

function toggleModifierGroup(groupId: string, checked: boolean) {
  if (!checked) {
    form.modifier_group_usages = form.modifier_group_usages.filter((usage) => usage.modifier_group_id !== groupId)
    return
  }

  form.modifier_group_usages.push({ modifier_group_id: groupId, required: false, min_select: 0, max_select: 1, sort_order: form.modifier_group_usages.length })
}

function updateModifierLimit(groupId: string, raw: string) {
  const usage = form.modifier_group_usages.find((item) => item.modifier_group_id === groupId)
  if (usage) usage.max_select = Number(raw)
}

function updateModifierRequired(groupId: string, required: boolean) {
  const usage = form.modifier_group_usages.find((item) => item.modifier_group_id === groupId)
  if (!usage || !props.requiredModifiersEnabled) return
  usage.required = required
  usage.min_select = required ? 1 : 0
}

function modifierError(groupId: string): string | undefined {
  const index = form.modifier_group_usages.findIndex((usage) => usage.modifier_group_id === groupId)
  if (index < 0) return undefined
  return form.errors[`modifier_group_usages.${index}.required`]
    ?? form.errors[`modifier_group_usages.${index}.max_select`]
}

const preview = ref<string | null>(props.product?.image_url ?? null)

const scanning = ref(false)
const scanSupported = isScanSupported()

function fillBarcode(value: string, format: string) {
  form.barcode = value

  const symbology = toSymbology(format)

  // Simbologi cuma ditimpa kalau dekodernya mengenalinya; QR (dan format lain
  // di luar daftar) dibiarkan apa adanya supaya pilihan yang sudah ada tidak hilang.
  if (symbology && BARCODE_TYPES.includes(symbology)) form.barcode_type = symbology
}

function pickImage(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0] ?? null
  form.image = file
  form.remove_image = false
  preview.value = file ? URL.createObjectURL(file) : null
}

function clearImage() {
  form.image = null
  form.remove_image = true
  preview.value = null
}

function submit() {
  // Ada unggahan file, jadi multipart; PUT dikirim lewat _method spoofing
  // (transform) karena PHP tidak mem-parse body multipart pada PUT.
  if (editing.value) {
    form.transform((data) => ({ ...data, _method: 'put' })).post(
      route('products.update', props.product!.id),
      { forceFormData: true },
    )

    return
  }

  form.post(route('products.store'), { forceFormData: true })
}
</script>

<template>
  <AppLayout :title="editing ? 'Ubah produk' : 'Produk baru'">
    <template #actions>
      <Button as="link" :href="route('products.index')" variant="ghost" size="sm">
          <ArrowLeft class="size-4" />
          Kembali
      </Button>
    </template>

    <form class="grid gap-4 lg:grid-cols-3" @submit.prevent="submit">
      <div class="space-y-4 lg:col-span-2">
        <Card title="Informasi produk">
          <div class="grid gap-4 sm:grid-cols-2">
            <FormField label="Nama" required :error="form.errors.name" class="sm:col-span-2">
              <Input v-model="form.name" :invalid="!!form.errors.name" placeholder="Kopi susu gula aren" />
            </FormField>

            <FormField label="Kategori" :error="form.errors.category_id">
              <select
                v-model="form.category_id"
                class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-sm
                       text-ink focus:border-brand focus:outline-none"
              >
                <option value="">Tanpa kategori</option>
                <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
            </FormField>

            <FormField label="SKU" :error="form.errors.sku" hint="Kode internal, harus unik di toko ini.">
              <Input v-model="form.sku" :invalid="!!form.errors.sku" placeholder="KOP-001" />
            </FormField>

            <FormField label="Barcode" :error="form.errors.barcode">
              <div class="flex gap-2">
                <Input
                  v-model="form.barcode"
                  :invalid="!!form.errors.barcode"
                  placeholder="8991234567890"
                  class="flex-1"
                />
                <Button
                  v-if="scanSupported"
                  variant="outline"
                  size="icon"
                  aria-label="Scan barcode dengan kamera"
                  title="Scan barcode"
                  @click="scanning = true"
                >
                  <ScanLine class="size-4" />
                </Button>
              </div>
            </FormField>

            <FormField label="Simbologi barcode" :error="form.errors.barcode_type">
              <select
                v-model="form.barcode_type"
                class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-sm
                       text-ink focus:border-brand focus:outline-none"
              >
                <option v-for="type in BARCODE_TYPES" :key="type" :value="type">{{ type }}</option>
              </select>
            </FormField>
          </div>
        </Card>

        <Card title="Harga & stok">
          <div class="grid gap-4 sm:grid-cols-2">
            <FormField label="Harga jual" required :error="form.errors.price" hint="Rupiah, tanpa desimal.">
              <MoneyInput v-model="form.price" :invalid="!!form.errors.price" />
            </FormField>

            <FormField label="Harga modal" :error="form.errors.cost" hint="Dipakai menghitung margin di laporan.">
              <MoneyInput v-model="form.cost" :invalid="!!form.errors.cost" />
            </FormField>

            <label class="flex items-center gap-3 rounded-xl border border-border p-3 sm:col-span-2">
              <input v-model="form.track_stock" type="checkbox" class="size-4 accent-brand" />
              <span class="min-w-0">
                <span class="block text-sm font-medium text-ink">Lacak stok</span>
                <span class="block text-xs text-ink-muted">
                  Stok berkurang otomatis setiap penjualan di kasir.
                </span>
              </span>
            </label>

            <FormField v-if="form.track_stock" label="Stok saat ini" :error="form.errors.stock">
              <Input v-model.number="form.stock" type="number" :invalid="!!form.errors.stock" />
            </FormField>
          </div>
        </Card>

        <Card title="Variasi produk" description="Pilih opsi seperti level pedas atau ukuran. Perubahan berlaku setelah sinkronisasi perangkat kasir.">
          <div v-if="modifierGroups.length" class="space-y-3">
            <fieldset v-for="group in modifierGroups" :key="group.id" class="rounded-xl border border-border p-4">
              <legend class="px-1 text-sm font-medium text-ink">{{ group.name }}</legend>
              <div class="flex flex-wrap gap-2">
                <span v-for="option in group.options" :key="option.id" class="rounded-full bg-surface-sunken px-2.5 py-1 text-xs text-ink-muted">
                  {{ option.name }}<template v-if="option.price_delta"> · +{{ formatRupiah(option.price_delta) }}</template>
                </span>
              </div>
              <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                <label class="flex items-center gap-2 text-sm text-ink">
                  <input type="checkbox" :checked="form.modifier_group_usages.some((usage) => usage.modifier_group_id === group.id)" class="size-4 accent-brand" @change="toggleModifierGroup(group.id, ($event.target as HTMLInputElement).checked)" />
                  Gunakan pada produk ini
                </label>
                <label v-if="form.modifier_group_usages.some((usage) => usage.modifier_group_id === group.id)" class="flex items-center gap-2 text-sm text-ink-muted">
                  Maks. pilihan
                  <select :value="form.modifier_group_usages.find((usage) => usage.modifier_group_id === group.id)?.max_select ?? 1" class="h-9 rounded-lg border border-border-strong bg-surface-raised px-2" @change="updateModifierLimit(group.id, ($event.target as HTMLSelectElement).value)">
                    <option v-for="limit in group.options.length" :key="limit" :value="limit">{{ limit }}</option>
                  </select>
                </label>
              </div>
              <label v-if="requiredModifiersEnabled && form.modifier_group_usages.some((usage) => usage.modifier_group_id === group.id)" class="mt-3 flex items-center gap-2 text-sm text-ink">
                <input type="checkbox" :checked="form.modifier_group_usages.find((usage) => usage.modifier_group_id === group.id)?.required ?? false" class="size-4 accent-brand" @change="updateModifierRequired(group.id, ($event.target as HTMLInputElement).checked)" />
                Wajib dipilih saat transaksi (minimal 1 pilihan)
              </label>
              <p v-if="modifierError(group.id)" role="alert" class="mt-2 text-xs text-danger">{{ modifierError(group.id) }}</p>
            </fieldset>
            <p class="text-xs text-ink-muted">Variasi dibuat dari menu Variasi Produk. {{ requiredModifiersEnabled ? 'Kelompok wajib meminta minimal satu pilihan sebelum transaksi selesai.' : 'Pilihan wajib belum aktif sampai APK kompatibel dirilis dan REQUIRED_MODIFIERS_ENABLED diaktifkan.' }}</p>
            <p v-if="form.errors.modifier_group_usages" role="alert" class="text-xs text-danger">{{ form.errors.modifier_group_usages }}</p>
          </div>
          <div v-else class="space-y-2 text-sm text-ink-muted">
            <p>Belum ada kelompok variasi. Buat kelompok opsi terlebih dahulu.</p>
            <Button as="link" :href="route('modifier-groups.index')" variant="outline" size="sm">Kelola variasi produk</Button>
          </div>
        </Card>
      </div>

      <div class="space-y-4">
        <Card title="Gambar">
          <div class="space-y-3">
            <div
              class="flex aspect-square w-full items-center justify-center overflow-hidden rounded-xl
                     border border-dashed border-border-strong bg-surface-sunken"
            >
              <img v-if="preview" :src="preview" alt="Pratinjau gambar produk" class="size-full object-cover" />
              <ImageOff v-else class="size-8 text-ink-subtle" />
            </div>

            <div class="flex gap-2">
              <label class="flex-1">
                <input type="file" accept="image/*" class="sr-only" @change="pickImage" />
                <span
                  class="inline-flex h-10 w-full cursor-pointer items-center justify-center gap-2 rounded-xl
                         border border-border-strong bg-surface-raised text-sm font-medium text-ink
                         transition hover:bg-surface-sunken"
                >
                  <Upload class="size-4" />
                  Pilih gambar
                </span>
              </label>
              <Button v-if="preview" variant="ghost" size="icon" aria-label="Hapus gambar" @click="clearImage">
                <X class="size-4" />
              </Button>
            </div>

            <p v-if="form.errors.image" class="text-xs text-danger">{{ form.errors.image }}</p>
            <p v-else class="text-xs text-ink-subtle">
              Maksimal 4 MB. Gambar ikut tersinkron ke aplikasi kasir.
            </p>
          </div>
        </Card>

        <Card title="Status">
          <label class="flex items-center gap-3">
            <input v-model="form.active" type="checkbox" class="size-4 accent-brand" />
            <span class="min-w-0">
              <span class="block text-sm font-medium text-ink">Aktif</span>
              <span class="block text-xs text-ink-muted">Produk nonaktif tidak muncul di kasir.</span>
            </span>
          </label>
        </Card>

        <div class="flex items-center gap-2">
          <Button type="submit" :disabled="form.processing" class="flex-1">
            {{ editing ? 'Simpan perubahan' : 'Simpan produk' }}
          </Button>
          <Button as="link" :href="route('products.index')" variant="ghost">Batal</Button>
        </div>
      </div>
    </form>

    <BarcodeScanner v-model:open="scanning" @detected="fillBarcode" />
  </AppLayout>
</template>
