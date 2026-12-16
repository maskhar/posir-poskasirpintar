<script setup lang="ts">
import BottomSheet from '@/components/common/BottomSheet.vue'
import CartLines from '@/components/pos/CartLines.vue'
import { Button } from '@/components/ui/button'
import { useCartStore } from '@/stores/cart'
import { formatRupiah } from '@/lib/money'
import { useSettingsStore } from '@/stores/settings'

defineProps<{ open: boolean }>()
const emit = defineEmits<{
  'update:open': [value: boolean]
  hold: []
  'open-bills': []
  pay: []
}>()

const cart = useCartStore()
const settings = useSettingsStore()
</script>

<template>
  <BottomSheet :open="open" title="Keranjang" @update:open="emit('update:open', $event)">
    <label class="block space-y-1 px-4 pt-4 text-xs font-medium text-muted-foreground">Nama pelanggan (opsional)<input v-model="cart.customerName" maxlength="120" autocomplete="off" placeholder="Contoh: Ibu Rina" class="h-11 w-full rounded-xl border border-border bg-card px-3 text-sm text-foreground" /></label>
    <CartLines />

    <section class="space-y-2 border-t border-border px-4 py-3">
      <p class="text-sm font-semibold">Diskon & voucher</p>
      <div class="grid grid-cols-[110px_1fr] gap-2">
        <select v-model="cart.discountMode" class="h-11 rounded-xl border border-border bg-background px-2 text-sm" aria-label="Jenis diskon"><option value="amount">Nominal Rp</option><option value="percentage">Persen %</option></select>
        <input v-model.number="cart.discountValue" type="number" min="0" :max="cart.discountMode === 'percentage' ? 100 : undefined" class="h-11 min-w-0 rounded-xl border border-border bg-background px-3 text-sm" aria-label="Nilai diskon" />
      </div>
      <select v-model="cart.voucherCode" class="h-11 w-full rounded-xl border border-border bg-background px-3 text-sm" aria-label="Voucher"><option :value="null">Tanpa voucher</option><option v-for="voucher in settings.activeVouchers" :key="voucher.code" :value="voucher.code">{{ voucher.name }} ({{ voucher.code }})</option></select>
    </section>

    <!-- Footer aksi pesanan -->
    <div class="sticky bottom-0 space-y-3 border-t border-border bg-background/95 p-4 backdrop-blur">
      <div class="flex items-center justify-between">
        <span class="text-sm text-muted-foreground">Total ({{ cart.count }} item)</span>
        <span class="text-lg font-bold">{{ formatRupiah(cart.total) }}</span>
      </div>
      <div v-if="settings.checkoutSettings.tax_enabled" class="flex justify-between text-xs text-muted-foreground"><span>{{ settings.checkoutSettings.tax_type.toUpperCase() }} ({{ (settings.checkoutSettings.tax_rate_bps / 100).toFixed(2) }}%)</span><span>{{ formatRupiah(cart.checkoutAmounts.tax) }}</span></div>
      <div v-if="cart.checkoutAmounts.roundingAmount" class="flex justify-between text-xs text-muted-foreground"><span>Pembulatan {{ settings.checkoutSettings.rounding_mode === 'up' ? 'ke atas' : 'ke bawah' }}</span><span>{{ formatRupiah(cart.checkoutAmounts.roundingAmount) }}</span></div>
      <Button variant="outline" class="w-full" @click="emit('open-bills')">
        Open Bills
      </Button>
      <div class="grid grid-cols-2 gap-2">
        <Button variant="outline" :disabled="cart.isEmpty" @click="cart.clear()">
          Kosongkan
        </Button>
        <Button variant="secondary" :disabled="cart.isEmpty" @click="emit('hold')">
          {{ cart.activeOpenBillId ? 'Simpan Perubahan' : 'Tahan Pesanan' }}
        </Button>
      </div>
      <Button class="w-full" :disabled="cart.isEmpty" @click="emit('pay')">Bayar</Button>
    </div>
  </BottomSheet>
</template>
