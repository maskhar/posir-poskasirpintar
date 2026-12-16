<script setup lang="ts">
import { ref } from 'vue'
import { Package, Minus, Plus, Trash2, Pencil } from 'lucide-vue-next'
import { Input } from '@/components/ui/input'
import { Button } from '@/components/ui/button'
import { useCartStore } from '@/stores/cart'
import { useMediaStore } from '@/stores/media'
import { formatRupiah } from '@/lib/money'

/**
 * Daftar baris keranjang + kontrol qty. Dipakai `CartSheet` (sheet keranjang)
 * dan `ScanPage` (mode scan kasir) — satu markup, biar keduanya gak divergen.
 */
withDefaults(defineProps<{ rowClass?: string }>(), { rowClass: 'px-5 py-3' })

const cart = useCartStore()
const media = useMediaStore()
const editing = ref<string | null>(null)
const qty = ref(1)
const discount = ref(0)
const negotiatedTotal = ref('')
const description = ref('')
const error = ref('')
function openEditor(id: string) {
  const line = cart.lines.find((item) => item.lineId === id)
  if (!line) return
  editing.value = id
  qty.value = line.qty
  discount.value = line.discount || 0
  negotiatedTotal.value = ''
  description.value = line.description || ''
  error.value = ''
}
function saveEditor() {
  const line = editing.value && cart.lines.find((item) => item.lineId === editing.value)
  if (!line) return
  const total = negotiatedTotal.value.trim()
  const resolvedDiscount = total === '' ? Number(discount.value) : (line.price + line.modifierTotal) * Number(qty.value) - Number(total)
  if (!cart.edit(line.productId, Number(qty.value), resolvedDiscount, description.value, line.lineId)) {
    error.value = 'Jumlah atau diskon tidak valid'
    return
  }
  editing.value = null
}
</script>

<template>
  <div class="divide-y divide-border">
    <div
      v-for="l in cart.lines"
      :key="l.lineId"
      class="flex items-center gap-3"
      :class="rowClass"
    >
      <div class="flex size-11 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-muted text-muted-foreground">
        <img
          v-if="media.url(l.image_path)"
          :src="media.url(l.image_path)!"
          :alt="l.name"
          class="size-full object-cover"
        />
        <Package v-else class="size-5" />
      </div>
      <button class="min-w-0 flex-1 text-left" @click="openEditor(l.lineId)">
        <p class="truncate text-sm font-medium">{{ l.name }}</p>
        <span v-if="l.isManual" class="mt-0.5 inline-flex rounded-full bg-warning/15 px-2 py-0.5 text-[10px] font-semibold text-warning-foreground">Input manual · sementara</span>
        <p v-if="l.modifiers.length" class="text-xs text-muted-foreground">{{ l.modifiers.map((item) => item.option_name).join(', ') }}</p>
        <p class="text-xs text-muted-foreground">{{ formatRupiah(l.price + l.modifierTotal) }} <span v-if="l.discount">· diskon {{ formatRupiah(l.discount) }}</span></p>
      </button>
      <button class="flex size-12 shrink-0 items-center justify-center rounded-lg" aria-label="Edit item" @click="openEditor(l.lineId)"><Pencil class="size-4" /></button>
      <div class="flex items-center gap-2">
        <button
          class="flex size-12 shrink-0 items-center justify-center rounded-full border border-border text-foreground active:scale-95"
          @click="cart.dec(l.productId, l.lineId)"
        >
          <component :is="l.qty <= 1 ? Trash2 : Minus" class="size-4" :class="l.qty <= 1 ? 'text-destructive' : ''" />
        </button>
        <span class="w-6 text-center text-sm font-semibold tabular-nums">{{ l.qty }}</span>
        <button
          class="flex size-12 shrink-0 items-center justify-center rounded-full border border-border text-foreground disabled:opacity-40 active:scale-95"
          :disabled="l.qty >= cart.maxQty(l)"
          @click="cart.inc(l.productId, l.lineId)"
        >
          <Plus class="size-4" />
        </button>
      </div>
    </div>
    <Teleport to="body">
      <div v-if="editing" role="dialog" aria-modal="true" aria-labelledby="cart-editor-title" class="fixed inset-0 z-[75] flex items-center justify-center bg-black/50 p-4">
        <div class="max-h-[90dvh] w-full max-w-xl space-y-4 overflow-y-auto rounded-2xl bg-card p-5 shadow-2xl">
          <div class="flex items-center justify-between gap-3">
            <h3 id="cart-editor-title" class="min-w-0 truncate text-lg font-bold">{{ cart.lines.find((item) => item.lineId === editing)?.name }}</h3>
            <Button variant="ghost" size="sm" aria-label="Tutup editor item" @click="editing = null">Tutup</Button>
          </div>
          <div class="flex justify-between border-b border-border pb-2 text-sm"><span>Harga satuan termasuk variasi</span><span>{{ formatRupiah((cart.lines.find((item) => item.lineId === editing)?.price ?? 0) + (cart.lines.find((item) => item.lineId === editing)?.modifierTotal ?? 0)) }}</span></div>
          <label class="block space-y-1 text-sm font-medium">Jumlah barang<Input v-model.number="qty" type="number" min="1" :max="cart.lines.find((item) => item.lineId === editing)?.stock" /></label>
          <label class="block space-y-1 text-sm font-medium">Diskon manual (nominal untuk seluruh baris)<Input v-model.number="discount" type="number" min="0" /></label>
          <label class="block space-y-1 text-sm font-medium">Harga nego untuk seluruh jumlah barang<Input v-model="negotiatedTotal" type="number" min="0" placeholder="Contoh: 50000 untuk 10 barang" /></label>
          <p class="text-xs text-muted-foreground">Isi harga nego untuk mengganti diskon manual. Harga katalog tetap tersimpan sebagai harga satuan.</p>
          <p class="text-sm font-semibold">Total: {{ formatRupiah(negotiatedTotal.trim() ? Number(negotiatedTotal) || 0 : Math.max(0, ((cart.lines.find((item) => item.lineId === editing)?.price ?? 0) + (cart.lines.find((item) => item.lineId === editing)?.modifierTotal ?? 0)) * Number(qty) - Number(discount))) }}</p>
          <label class="block space-y-1 text-sm font-medium">Deskripsi (opsional)<Input v-model="description" maxlength="120" /></label>
          <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
          <div class="grid grid-cols-2 gap-2"><Button variant="outline" @click="editing = null">Batal</Button><Button @click="saveEditor">Simpan</Button></div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
