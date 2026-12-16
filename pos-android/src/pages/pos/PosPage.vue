<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Network } from '@capacitor/network'
import { useRoute, useRouter, RouterLink } from 'vue-router'
import { storeToRefs } from 'pinia'
import AppHeader from '@/components/layout/AppHeader.vue'
import BottomSheet from '@/components/common/BottomSheet.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import CartSheet from '@/components/pos/CartSheet.vue'
import CartLines from '@/components/pos/CartLines.vue'
import OpenBillsSheet from '@/components/pos/OpenBillsSheet.vue'
import PaymentDialog from '@/components/pos/PaymentDialog.vue'
import { Input } from '@/components/ui/input'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'
import MoneyInput from '@/components/common/MoneyInput.vue'
import {
  Package, Search, ShoppingCart, Check, Printer, PlusCircle, DoorOpen, DoorClosed, ScanLine,
  ReceiptText, Trash2, X, Plus, Minus,
} from 'lucide-vue-next'
import { useProductsStore } from '@/stores/products'
import { useCategoriesStore } from '@/stores/categories'
import { useMediaStore } from '@/stores/media'
import { useCartStore } from '@/stores/cart'
import { useSalesStore } from '@/stores/sales'
import { useSettingsStore } from '@/stores/settings'
import { useCashierStore } from '@/stores/cashier'
import { usePrinterStore } from '@/stores/printer'
import { capabilities } from '@/services/capabilities/registry'
import type { PrinterCapability } from '@/services/capabilities/registry'
import { CheckoutError, type CheckoutResult } from '@/services/checkout.service'
import type { CartLine } from '@/stores/cart'
import type { PaymentAllocation, Sale } from '@/db/types'
import type { Product } from '@/db/types'
import { getDb } from '@/db/sqlite'
import { availableModifierQuantity, productModifierChoices, selectedModifierSnapshots, type ModifierChoice } from '@/services/modifierSelection'
import { buildReceipt } from '@/lib/receipt'
import { formatRupiah } from '@/lib/money'
import { manualItemDraft, validManualItemPrice } from '@/lib/manualItemFlow'
import { cn } from '@/lib/utils'
import { useAccountStore } from '@/stores/account'
import { sharePaymentEvidence } from '@/services/paymentEvidence.service'

const route = useRoute()
const router = useRouter()
const products = useProductsStore()
const categories = useCategoriesStore()
const media = useMediaStore()
const cart = useCartStore()
const sales = useSalesStore()
const settings = useSettingsStore()
const account = useAccountStore()
const evidenceWarning = ref<string | null>(null)
const evidenceQueued = ref(false)
const cashier = useCashierStore()
const { filtered, query, categoryFilter } = storeToRefs(products)
const { openBills } = storeToRefs(sales)

const showCart = ref(false)
const showPayment = ref(false)
const showOpenBills = ref(false)
const showHoldForm = ref(false)
const showDiscardConfirm = ref(false)
const showManualItemForm = ref(false)
const paying = ref(false)
const holding = ref(false)
const success = ref(false)
const scannerReady = ref(false)
const lastResult = ref<CheckoutResult | null>(null)
const holdLabel = ref('')
const selectedDiscardBill = ref<Sale | null>(null)
const openBillBusyId = ref<string | null>(null)
const operationError = ref<string | null>(null)
const manualName = ref('')
const manualPrice = ref(0)
const manualStep = ref<'price' | 'description'>('price')
const manualItemError = ref('')
const modifierProduct = ref<Product | null>(null)
const modifierChoices = ref<ModifierChoice[]>([])
const modifierSelected = ref<string[]>([])
const modifierQuantity = ref(1)
const offline = ref(false)
let networkListener: { remove: () => Promise<void> } | null = null
const protectedOfflineStock = computed(() => account.restrictedDeviceMode || account.currentStore?.role === 'cashier')
const offlineStockRestricted = computed(() => offline.value && protectedOfflineStock.value && filtered.value.some((product) => product.track_stock && product.stock <= 2))
const modifierMaxQuantity = computed(() => modifierProduct.value
  ? availableModifierQuantity(modifierProduct.value, cart.lines, offline.value && protectedOfflineStock.value ? 2 : 0)
  : 0)
const modifierUnitPrice = computed(() => (modifierProduct.value?.price ?? 0) + modifierChoices.value
  .flatMap((choice) => choice.options)
  .filter((option) => modifierSelected.value.includes(option.id))
  .reduce((total, option) => total + option.price_delta, 0))

const headerSubtitle = computed(() => {
  if (cart.activeOpenBillId) {
    return `Open Bill: ${cart.activeOpenBillLabel ?? cart.activeOpenBillId}`
  }
  return cart.count ? `${cart.count} item di keranjang` : 'Ketuk produk untuk menambah'
})

onMounted(async () => {
  offline.value = !(await Network.getStatus()).connected
  networkListener = await Network.addListener('networkStatusChange', ({ connected }) => { offline.value = !connected })
  scannerReady.value = await capabilities.has('scanner')
  await Promise.all([products.load(), categories.load(), cashier.load()])
  await media.ensure(products.items.map((p) => p.image_path))

  // Balik dari mode scan lewat tombol Bayar (/pos?pay=1): langsung buka dialog
  // pembayaran. Checkout tetap satu jalur di halaman ini — gak ada duplikasi.
  if (route.query.pay === '1') {
    void router.replace('/pos')
    if (!cart.isEmpty && cashier.isOpen) showPayment.value = true
    else if (!cashier.isOpen) operationError.value = 'Buka sesi kasir sebelum menerima pembayaran.'
  }
})

onUnmounted(() => { void networkListener?.remove() })

function setFilter(id: string | null) {
  categoryFilter.value = categoryFilter.value === id ? null : id
}

function soldOut(stock: number, track: number) {
  return !!track && (stock <= 0 || (offline.value && protectedOfflineStock.value && stock <= 2))
}

async function addProduct(product: Product) {
  operationError.value = null
  try {
    const choices = await productModifierChoices(getDb(), product.id)
    if (!choices.length) {
      cart.add(product)
      return
    }
    modifierProduct.value = product
    modifierChoices.value = choices
    modifierSelected.value = []
    modifierQuantity.value = 1
  } catch (error) {
    operationError.value = error instanceof Error ? error.message : 'Variasi produk gagal dimuat.'
  }
}

function confirmModifierSelection() {
  if (!modifierProduct.value) return
  operationError.value = null
  try {
    const selected = selectedModifierSnapshots(modifierChoices.value, modifierSelected.value)
    if (modifierQuantity.value > modifierMaxQuantity.value) {
      throw new Error('Stok produk untuk jumlah ini tidak mencukupi.')
    }
    for (let quantity = 0; quantity < modifierQuantity.value; quantity++) {
      cart.add(modifierProduct.value, selected)
    }
    modifierProduct.value = null
  } catch (error) {
    operationError.value = error instanceof Error ? error.message : 'Pilih variasi produk.'
  }
}

function toggleModifier(id: string, checked: boolean) {
  const choice = modifierChoices.value.find(({ options }) => options.some((option) => option.id === id))
  if (checked && choice) {
    const currentCount = modifierSelected.value.filter((selected) => choice.options.some((option) => option.id === selected)).length
    if (currentCount >= choice.assignment.max_select) {
      operationError.value = `Pilih maksimal ${choice.assignment.max_select} opsi untuk ${choice.group.name}.`
      return
    }
  }
  operationError.value = null
  modifierSelected.value = checked
    ? [...modifierSelected.value, id]
    : modifierSelected.value.filter((selected) => selected !== id)
}

function checkoutLines() {
  return cart.lines.map((line) => ({
    productId: line.isManual ? null : line.productId,
    isManual: !!line.isManual,
    name: line.name,
    price: line.price,
    modifiers: line.modifiers,
    modifierTotal: line.modifierTotal,
    qty: line.qty,
    discount: line.discount,
    description: line.description,
  }))
}

function checkoutPricing() {
  return {
    discountMode: cart.discountMode,
    discountValue: cart.discountValue,
    voucherCode: cart.voucherCode,
    settings: settings.checkoutSettings,
    vouchers: settings.activeVouchers,
  }
}

function openManualItemForm() {
  manualName.value = ''
  manualPrice.value = 0
  manualStep.value = 'price'
  manualItemError.value = ''
  showManualItemForm.value = true
}

function continueManualItem() {
  if (!validManualItemPrice(manualPrice.value)) {
    manualItemError.value = 'Masukkan harga satuan lebih dari Rp0.'
    return
  }
  manualItemError.value = ''
  manualStep.value = 'description'
}

function addManualItem() {
  const draft = manualItemDraft(manualPrice.value, manualName.value)
  if (!draft || !cart.addManual(draft.name, draft.price)) {
    manualItemError.value = 'Isi keterangan item (maksimal 120 karakter) dan harga valid.'
    return
  }
  showManualItemForm.value = false
}

async function refreshPosState() {
  await products.load()
  await media.ensure(products.items.map((product) => product.image_path))
  await cashier.refreshSummary()
}

function openHoldForm() {
  operationError.value = null
  holdLabel.value = cart.activeOpenBillLabel ?? ''
  showHoldForm.value = true
}

async function submitHold() {
  if (cart.isEmpty || holding.value) return

  holding.value = true
  operationError.value = null
  try {
    const label = holdLabel.value.trim() || null
    if (cart.activeOpenBillId) {
      await sales.rehold({
        saleId: cart.activeOpenBillId,
        deviceId: settings.deviceId,
        lines: checkoutLines(),
        discount: cart.discount,
        checkoutPricing: { ...checkoutPricing(), settings: { ...settings.checkoutSettings, tax_enabled: false, rounding_enabled: false } },
        label,
        customerName: cart.customerName,
      })
    } else {
      await sales.hold({
        lines: checkoutLines(),
        discount: cart.discount,
        checkoutPricing: { ...checkoutPricing(), settings: { ...settings.checkoutSettings, tax_enabled: false, rounding_enabled: false } },
        devicePrefix: settings.devicePrefix || 'POS',
        deviceId: settings.deviceId,
        label,
        customerName: cart.customerName,
      })
    }
    cart.clear()
    showHoldForm.value = false
    showCart.value = false
    await refreshPosState()
  } catch (error) {
    if (error instanceof CheckoutError) {
      operationError.value = error.message
      return
    }
    throw error
  } finally {
    holding.value = false
  }
}

async function openOpenBills() {
  operationError.value = null
  showCart.value = false
  showOpenBills.value = true
  await sales.load()
}

function restoreOpenBill(result: CheckoutResult): boolean {
  const lines: CartLine[] = []
  for (const item of result.items) {
    if (item.product_id === null && item.origin !== 'manual') return false
    const product = item.product_id ? products.items.find((entry) => entry.id === item.product_id) : undefined
    const cartProductId = item.product_id ?? `manual:${item.id}`
    lines.push({
      lineId: `${cartProductId}:${item.modifiers_snapshot ?? '[]'}`,
      productId: cartProductId,
      name: item.name_snapshot,
      price: item.price_snapshot,
      modifiers: JSON.parse(item.modifiers_snapshot || '[]'),
      modifierTotal: item.modifier_total_snapshot ?? 0,
      qty: item.qty,
      discount: item.discount,
      description: '',
      image_path: product?.image_path ?? null,
      track_stock: product?.track_stock ?? 0,
      stock: product?.stock ?? 0,
      isManual: item.origin === 'manual',
    })
  }

  cart.loadOpenBill({
    bill: {
      id: result.sale.id,
      label: result.sale.open_bill_label ?? result.sale.number,
    },
    snapshot: {
      lines,
      discount: 0,
      discountMode: result.sale.discount_mode ?? 'amount',
      discountValue: result.sale.discount_value ?? result.sale.discount,
      voucherCode: result.sale.voucher_code ?? null,
      customerName: result.sale.customer_name ?? '',
    },
  })
  return true
}

async function resumeOpenBill(bill: Sale) {
  if (!cart.isEmpty) {
    operationError.value = 'Kosongkan atau tahan keranjang aktif sebelum melanjutkan Open Bill lain.'
    return
  }

  openBillBusyId.value = bill.id
  operationError.value = null
  try {
    const result = await sales.resume({ saleId: bill.id, deviceId: settings.deviceId })
    if (!restoreOpenBill(result)) {
      operationError.value = 'Open Bill tidak dapat dilanjutkan karena ada item tanpa produk.'
      return
    }
    showOpenBills.value = false
    showCart.value = true
  } catch (error) {
    if (error instanceof CheckoutError) {
      operationError.value = error.message
      return
    }
    throw error
  } finally {
    openBillBusyId.value = null
  }
}

function requestDiscardOpenBill(bill: Sale) {
  if (settings.deviceId === '' || bill.origin_device_id !== settings.deviceId) {
    operationError.value = 'Open Bill dari perangkat lain hanya dapat dilihat.'
    return
  }
  operationError.value = null
  selectedDiscardBill.value = bill
  showDiscardConfirm.value = true
}

async function discardOpenBill() {
  const bill = selectedDiscardBill.value
  if (bill === null || openBillBusyId.value !== null) return

  openBillBusyId.value = bill.id
  operationError.value = null
  try {
    await sales.discard({ saleId: bill.id, deviceId: settings.deviceId })
    if (cart.activeOpenBillId === bill.id) cart.clear()
    selectedDiscardBill.value = null
    showDiscardConfirm.value = false
  } catch (error) {
    if (error instanceof CheckoutError) {
      operationError.value = error.message
      return
    }
    throw error
  } finally {
    openBillBusyId.value = null
  }
}

async function pay({ paid, paymentMethod, paymentAllocations, evidence }: { paid: number; paymentMethod: string; paymentAllocations?: PaymentAllocation[]; evidence?: { photo: File; paymentMethod?: 'qris' | 'transfer' | 'edc'; amount?: number; merchantReference?: string } }) {
  paying.value = true
  operationError.value = null
  try {
    const activeSessionId = cashier.current?.id
    if (!activeSessionId) throw new CheckoutError({ kind: 'session-required' })
    if (evidence && (!account.isAuthenticated || account.currentStore?.role !== 'cashier' || !account.currentStoreId || !settings.deviceId)) {
      throw new CheckoutError({ kind: 'invalid-input', reason: 'Bukti foto Cloud hanya untuk Kasir yang login ke outlet aktif.' })
    }
    const activeOpenBillId = cart.activeOpenBillId
    const payment = {
      lines: checkoutLines(),
      paid,
      paymentMethod,
      ...(paymentAllocations ? { paymentAllocations } : {}),
      discount: cart.discount,
      checkoutPricing: checkoutPricing(),
      sessionId: activeSessionId,
      customerName: cart.customerName,
      ...(evidence ? { evidence: { ...evidence, storeId: account.currentStoreId!, deviceId: settings.deviceId } } : {}),
    }
    const res = activeOpenBillId
      ? await sales.completeOpenBill({
          ...payment,
          saleId: activeOpenBillId,
          deviceId: settings.deviceId,
        })
      : await sales.checkout({
          ...payment,
          devicePrefix: settings.devicePrefix || 'POS',
        })
    lastResult.value = res
    evidenceQueued.value = !!evidence
    evidenceWarning.value = null
    showPayment.value = false
    showCart.value = false
    cart.clear()
    success.value = true
    try {
      await refreshPosState()
    } catch (error) {
      evidenceWarning.value = `Transaksi tersimpan. Penyegaran tampilan gagal: ${error instanceof Error ? error.message : String(error)}`
    }
  } catch (error) {
    operationError.value = error instanceof Error ? error.message : String(error)
    return
  } finally {
    paying.value = false
  }
}

function requestPayment() {
  if (!cashier.isOpen) {
    operationError.value = 'Buka sesi kasir sebelum menerima pembayaran.'
    showPayment.value = false
    return
  }
  operationError.value = null
  showCart.value = false
  showPayment.value = true
}

async function printReceipt() {
  if (!lastResult.value) return
  const printer = capabilities.get<PrinterCapability>('printer')
  if (!printer) return
  await printer.print(
    buildReceipt(lastResult.value.sale, lastResult.value.items, {
      storeName: settings.storeName,
      storeOwner: settings.storeOwner,
      storeAddress: account.currentStore?.address,
      storePhone: account.currentStore?.phone,
      cashierName: account.user?.name,
      width: usePrinterStore().paperWidth,
      logo: settings.receiptLogo,
      header: settings.receiptHeader,
      footer: settings.receiptFooter,
      compact: settings.receiptCompact,
      oneLine: settings.receiptOneLine,
      showBrand: settings.receiptShowBrand,
      showStoreAddress: settings.receiptShowAddress,
      showStorePhone: settings.receiptShowPhone,
      showCashierName: settings.receiptShowCashier,
      showCustomerName: settings.receiptShowCustomer,
      showPaymentMethod: settings.receiptShowPaymentMethod,
      showDiscount: settings.receiptShowDiscount,
      showTax: settings.receiptShowTax,
    }),
  )
}

async function shareEvidence() {
  if (!lastResult.value) return
  try {
    await sharePaymentEvidence(lastResult.value.sale.id)
  } catch (error) {
    evidenceWarning.value = error instanceof Error ? error.message : String(error)
  }
}

function newTransaction() {
  success.value = false
  lastResult.value = null
}
</script>

<template>
  <div class="flex h-full flex-col">
    <AppHeader title="Point of Sale" :subtitle="headerSubtitle">
      <template #actions>
        <Button variant="outline" size="sm" class="gap-1.5" @click="openOpenBills">
          <ReceiptText class="size-4" /> Open Bills
        </Button>
      </template>
    </AppHeader>

    <!-- Search + filter -->
    <div class="shrink-0 space-y-3 border-b border-border bg-background px-4 py-3">
      <div class="flex gap-2">
        <div class="relative flex-1">
          <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
          <Input v-model="query" placeholder="Cari produk / SKU / barcode" class="pl-9" />
        </div>
        <Button
          v-if="scannerReady"
          variant="outline"
          size="icon"
          title="Scan barcode"
          @click="router.push('/pos/scan')"
        >
          <ScanLine class="size-5" />
        </Button>
        <Button variant="outline" size="sm" class="min-h-10 shrink-0 gap-1.5" @click="openManualItemForm">
          <PlusCircle class="size-4" /> Item manual
        </Button>
      </div>
      <div v-if="categories.items.length" class="no-scrollbar -mx-1 flex gap-2 overflow-x-auto px-1">
        <button
          class="shrink-0 rounded-full border px-3 py-1 text-xs font-medium transition"
          :class="cn(!categoryFilter ? 'border-primary bg-primary text-primary-foreground' : 'border-border text-muted-foreground')"
          @click="setFilter(null)"
        >
          Semua
        </button>
        <button
          v-for="c in categories.items"
          :key="c.id"
          class="shrink-0 rounded-full border px-3 py-1 text-xs font-medium transition"
          :class="cn(categoryFilter === c.id ? 'border-primary bg-primary text-primary-foreground' : 'border-border text-muted-foreground')"
          @click="setFilter(c.id)"
        >
          {{ c.name }}
        </button>
      </div>
    </div>

    <!-- Status sesi kasir -->
    <RouterLink
      v-if="!cashier.isOpen"
      to="/cashier"
      class="flex shrink-0 items-center gap-2 border-b border-warning/40 bg-warning/15 px-4 py-2 text-xs text-warning-foreground"
    >
      <DoorClosed class="size-3.5" />
      <span class="flex-1">Kasir belum dibuka — pembayaran terkunci sampai sesi dibuka.</span>
      <span class="font-semibold underline">Buka</span>
    </RouterLink>
    <RouterLink
      v-else
      to="/cashier"
      class="flex shrink-0 items-center gap-2 border-b border-success/20 bg-success/10 px-4 py-2 text-xs text-success"
    >
      <DoorOpen class="size-3.5" />
      <span class="flex-1">Kasir terbuka · perkiraan laci {{ formatRupiah(cashier.summary?.expectedCash ?? 0) }}</span>
    </RouterLink>

    <div v-if="offlineStockRestricted" role="status" class="shrink-0 border-b border-warning/30 bg-warning/10 px-4 py-2 text-xs font-medium text-warning-foreground">
      Stok habis untuk transaksi offline — stok tersisa 2 atau kurang hanya bisa dijual setelah sinkronisasi online.
    </div>

    <!-- Catalog and persistent checkout panel on tablet/desktop landscape -->
    <div class="flex min-h-0 flex-1 flex-col lg:flex-row">
    <div class="min-h-0 flex-1 overflow-y-auto">
      <div
        v-if="filtered.length"
        class="grid grid-cols-2 gap-3 p-4 sm:grid-cols-3 lg:grid-cols-3 xl:grid-cols-4"
      >
        <button
          v-for="p in filtered"
          :key="p.id"
          type="button"
          :disabled="soldOut(p.stock, p.track_stock)"
          class="group relative flex flex-col overflow-hidden rounded-2xl border border-border bg-card text-left shadow-sm transition active:scale-[.97] disabled:opacity-50"
          @click="addProduct(p)"
        >
          <div class="relative flex aspect-square items-center justify-center overflow-hidden bg-muted text-muted-foreground">
            <img
              v-if="media.url(p.image_path)"
              :src="media.url(p.image_path)!"
              :alt="p.name"
              class="size-full object-cover"
            />
            <Package v-else class="size-8" />
            <!-- Badge qty di keranjang -->
            <span
              v-if="cart.lines.some((line) => line.productId === p.id)"
              class="absolute right-1.5 top-1.5 flex min-w-6 items-center justify-center rounded-full bg-primary px-1.5 text-xs font-bold text-primary-foreground shadow"
            >
              {{ cart.lines.filter((line) => line.productId === p.id).reduce((sum, line) => sum + line.qty, 0) }}
            </span>
            <span
              v-if="soldOut(p.stock, p.track_stock)"
              class="absolute inset-x-0 bottom-0 bg-black/60 py-0.5 text-center text-[10px] font-semibold text-white"
            >
              {{ offline && protectedOfflineStock && p.stock <= 2 ? 'Stok tidak tersedia offline' : 'Habis' }}
            </span>
          </div>
          <div class="flex flex-1 flex-col p-2.5">
            <p class="line-clamp-2 text-xs font-medium leading-snug">{{ p.name }}</p>
            <p class="mt-1 text-sm font-bold text-info">{{ formatRupiah(p.price) }}</p>
            <p v-if="p.track_stock" class="text-[11px] text-muted-foreground">Stok {{ p.stock }}</p>
          </div>
        </button>
      </div>

      <EmptyState
        v-else
        :icon="Package"
        :title="query || categoryFilter ? 'Produk tidak ditemukan' : 'Belum ada produk'"
        description="Tambahkan produk dulu di menu Produk untuk mulai berjualan."
      >
        <Button variant="outline" @click="router.push('/products')">Ke Produk</Button>
      </EmptyState>
    </div>

    <!-- Persistent order panel on wide landscape layouts -->
    <aside class="hidden min-h-0 w-[22rem] shrink-0 flex-col border-l border-border bg-background lg:flex xl:w-[26rem]">
      <div class="flex items-center gap-2 border-b border-border p-4">
        <ShoppingCart class="size-5" />
        <h2 class="min-w-0 flex-1 truncate font-semibold">{{ cart.activeOpenBillLabel || 'Pesanan Baru' }}</h2>
        <Button variant="outline" size="sm" @click="openOpenBills">Pilih pesanan</Button>
        <Button v-if="cart.activeOpenBillId" variant="ghost" size="icon" aria-label="Buang pesanan" @click="requestDiscardOpenBill({ id: cart.activeOpenBillId, number: cart.activeOpenBillLabel ?? cart.activeOpenBillId, origin_device_id: settings.deviceId } as Sale)"><Trash2 class="size-4" /></Button>
        <Button v-else variant="ghost" size="sm" :disabled="cart.isEmpty" @click="cart.clear()">Kosongkan</Button>
      </div>
      <label class="block space-y-1 px-4 pt-3 text-xs font-medium text-muted-foreground">Nama pelanggan (opsional)<Input v-model="cart.customerName" maxlength="120" autocomplete="off" placeholder="Contoh: Ibu Rina" /></label>
      <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain">
        <CartLines v-if="cart.lines.length > 0" :key="`cart-lines-${cart.lines.length}-${cart.count}`" row-class="px-4 py-3" />
        <div v-else class="p-6 text-center text-sm text-muted-foreground">Belum ada item dalam pesanan.</div>
      </div>
      <div class="shrink-0 space-y-3 border-t border-border p-4">
        <div class="flex justify-between text-sm"><span class="text-muted-foreground">Subtotal</span><span>{{ formatRupiah(cart.subtotal) }}</span></div>
        <div class="grid grid-cols-[110px_1fr] gap-2">
          <select v-model="cart.discountMode" class="h-10 rounded-xl border border-border bg-background px-2 text-xs" aria-label="Jenis diskon"><option value="amount">Diskon Rp</option><option value="percentage">Diskon %</option></select>
          <Input v-model.number="cart.discountValue" type="number" min="0" :max="cart.discountMode === 'percentage' ? 100 : undefined" aria-label="Nilai diskon" />
        </div>
        <select v-model="cart.voucherCode" class="h-10 w-full rounded-xl border border-border bg-background px-3 text-xs" aria-label="Voucher"><option :value="null">Tanpa voucher</option><option v-for="voucher in settings.activeVouchers" :key="voucher.code" :value="voucher.code">{{ voucher.name }} ({{ voucher.code }})</option></select>
        <div v-if="cart.checkoutAmounts.discount || cart.checkoutAmounts.voucherDiscount" class="space-y-1 text-xs text-muted-foreground">
          <div class="flex justify-between"><span>Diskon</span><span>-{{ formatRupiah(cart.checkoutAmounts.discount - cart.checkoutAmounts.voucherDiscount) }}</span></div>
          <div v-if="cart.checkoutAmounts.voucherDiscount" class="flex justify-between"><span>Voucher {{ cart.checkoutAmounts.voucherCode }}</span><span>-{{ formatRupiah(cart.checkoutAmounts.voucherDiscount) }}</span></div>
        </div>
        <div v-if="settings.checkoutSettings.tax_enabled" class="flex justify-between text-xs text-muted-foreground"><span>{{ settings.checkoutSettings.tax_type.toUpperCase() }} ({{ (settings.checkoutSettings.tax_rate_bps / 100).toFixed(2) }}%)</span><span>{{ formatRupiah(cart.checkoutAmounts.tax) }}</span></div>
        <div v-if="cart.checkoutAmounts.roundingAmount" class="flex justify-between text-xs text-muted-foreground"><span>Pembulatan</span><span>{{ formatRupiah(cart.checkoutAmounts.roundingAmount) }}</span></div>
        <div class="flex justify-between text-lg font-bold"><span>Total</span><span>{{ formatRupiah(cart.total) }}</span></div>
        <div class="grid grid-cols-2 gap-2">
          <Button variant="outline" :disabled="cart.isEmpty" @click="openHoldForm">{{ cart.activeOpenBillId ? 'Simpan' : 'Tahan' }}</Button>
          <Button :disabled="cart.isEmpty || !cashier.isOpen" @click="requestPayment">Bayar</Button>
        </div>
      </div>
    </aside>
    </div>

    <!-- Bar keranjang — footer nempel di atas BottomNav -->
    <Transition name="cartbar">
      <div v-if="!cart.isEmpty" class="shrink-0 border-t border-border bg-background p-3 lg:hidden">
        <button
          class="flex w-full items-center gap-3 rounded-2xl bg-primary px-4 py-3 text-primary-foreground shadow-lg transition active:scale-[.99]"
          @click="showCart = true"
        >
          <div class="relative">
            <ShoppingCart class="size-6" />
            <span class="absolute -right-2 -top-2 flex min-w-5 items-center justify-center rounded-full bg-white px-1 text-[11px] font-bold text-primary">
              {{ cart.count }}
            </span>
          </div>
          <span class="flex-1 truncate text-left text-sm font-semibold">
            {{ cart.activeOpenBillId ? `Open Bill: ${cart.activeOpenBillLabel ?? cart.activeOpenBillId}` : 'Lihat Keranjang' }}
          </span>
          <span class="text-base font-bold">{{ formatRupiah(cart.total) }}</span>
        </button>
      </div>
    </Transition>

    <CartSheet
      v-model:open="showCart"
      @hold="openHoldForm"
      @open-bills="openOpenBills"
      @pay="requestPayment"
    />
    <PaymentDialog v-model:open="showPayment" :total="cart.total" :busy="paying" @confirm="pay" />
    <BottomSheet v-model:open="showManualItemForm" title="Input item manual">
      <div class="space-y-4 p-5">
        <p class="text-xs font-medium text-muted-foreground">Langkah {{ manualStep === 'price' ? '1' : '2' }} dari 2 · {{ manualStep === 'price' ? 'Harga' : 'Keterangan' }}</p>
        <form v-if="manualStep === 'price'" class="space-y-4" @submit.prevent="continueManualItem">
          <p class="text-sm text-muted-foreground">Masukkan harga terlebih dahulu. Item masuk daftar produk hanya setelah pembayaran berhasil.</p>
          <label class="block space-y-1 text-sm font-medium">Harga satuan (Rp)<MoneyInput v-model="manualPrice" class="h-12 text-lg" /></label>
          <p v-if="manualItemError" role="alert" class="text-sm text-destructive">{{ manualItemError }}</p>
          <div class="grid grid-cols-2 gap-2"><Button type="button" variant="outline" class="min-h-12" @click="showManualItemForm = false">Batal</Button><Button type="submit" class="min-h-12">Lanjut</Button></div>
        </form>
        <form v-else class="space-y-4" @submit.prevent="addManualItem">
          <p class="text-sm text-muted-foreground">Harga {{ formatRupiah(manualPrice) }}. Isi keterangan yang akan tampil di keranjang dan struk.</p>
          <label class="block space-y-1 text-sm font-medium">Keterangan item<Input v-model="manualName" maxlength="120" required autofocus placeholder="Contoh: Nasi Goreng Putih" /></label>
          <p class="text-xs text-muted-foreground">Item tetap sementara. Hapus dari keranjang sebelum dibayar: tidak ada produk baru di katalog.</p>
          <p v-if="manualItemError" role="alert" class="text-sm text-destructive">{{ manualItemError }}</p>
          <div class="grid grid-cols-2 gap-2"><Button type="button" variant="outline" class="min-h-12" @click="manualItemError = ''; manualStep = 'price'">Ubah harga</Button><Button type="submit" class="min-h-12">Tambah ke keranjang</Button></div>
        </form>
      </div>
    </BottomSheet>
    <OpenBillsSheet
      v-model:open="showOpenBills"
      :bills="openBills"
      :device-id="settings.deviceId"
      :cart-has-lines="!cart.isEmpty"
      :busy-bill-id="openBillBusyId"
      @resume="resumeOpenBill"
      @discard="requestDiscardOpenBill"
    />

    <BottomSheet :open="modifierProduct !== null" :title="`Pilih variasi ${modifierProduct?.name ?? ''}`" @update:open="(open: boolean) => { if (!open) modifierProduct = null }">
      <div class="space-y-4 p-5">
        <p class="text-sm text-muted-foreground">Pilih variasi sebelum item masuk keranjang. Harga tambahan dihitung per satuan.</p>
        <fieldset v-for="choice in modifierChoices" :key="choice.group.id" class="space-y-2 rounded-xl border border-border p-4">
          <legend class="px-1 text-sm font-semibold">{{ choice.group.name }} · {{ choice.assignment.required ? 'Wajib' : 'Opsional' }} · {{ choice.assignment.min_select }}-{{ choice.assignment.max_select }} pilihan</legend>
          <label v-for="option in choice.options" :key="option.id" class="flex min-h-12 items-center gap-3 text-sm">
            <input type="checkbox" :checked="modifierSelected.includes(option.id)" class="size-5 accent-primary" @change="toggleModifier(option.id, ($event.target as HTMLInputElement).checked)" />
            <span class="min-w-0 flex-1">{{ option.name }}</span><span v-if="option.price_delta" class="font-semibold">+ {{ formatRupiah(option.price_delta) }}</span>
          </label>
          <p v-if="!choice.options.length" class="text-sm text-destructive">Variasi belum memiliki pilihan aktif. Sinkronkan katalog.</p>
        </fieldset>
        <div class="flex items-center justify-between gap-2 rounded-xl border border-border p-3">
          <div class="min-w-0">
            <p class="text-sm font-semibold">Jumlah</p>
            <p v-if="modifierProduct?.track_stock" class="text-xs text-muted-foreground">Tersedia: {{ modifierMaxQuantity }} item</p>
          </div>
          <div class="flex items-center gap-2">
            <Button type="button" variant="outline" size="icon" class="size-12 shrink-0" aria-label="Kurangi jumlah" :disabled="modifierQuantity <= 1" @click="modifierQuantity--"><Minus class="size-4" /></Button>
            <output class="min-w-8 text-center text-base font-semibold tabular-nums" aria-label="Jumlah item">{{ modifierQuantity }}</output>
            <Button type="button" variant="outline" size="icon" class="size-12 shrink-0" aria-label="Tambah jumlah" :disabled="modifierQuantity >= modifierMaxQuantity" @click="modifierQuantity++"><Plus class="size-4" /></Button>
          </div>
        </div>
        <p class="text-right text-sm text-muted-foreground">Total {{ modifierQuantity }} item: <strong class="text-foreground">{{ formatRupiah(modifierUnitPrice * modifierQuantity) }}</strong></p>
        <p v-if="operationError" role="alert" class="text-sm text-destructive">{{ operationError }}</p>
        <div class="grid grid-cols-2 gap-2"><Button variant="outline" class="min-h-12" @click="modifierProduct = null">Batal</Button><Button class="min-h-12" :disabled="modifierMaxQuantity < 1" @click="confirmModifierSelection">Tambah {{ modifierQuantity }} item</Button></div>
      </div>
    </BottomSheet>

    <BottomSheet v-model:open="showHoldForm" :title="cart.activeOpenBillId ? 'Simpan Perubahan Open Bill' : 'Tahan Pesanan'">
      <form class="space-y-5 p-5" @submit.prevent="submitHold">
        <div class="space-y-2">
          <Label for="open-bill-label">Label pesanan</Label>
          <Input
            id="open-bill-label"
            v-model="holdLabel"
            autocomplete="off"
            placeholder="Contoh: Meja 4 / Nama pelanggan"
          />
          <p class="text-xs leading-relaxed text-muted-foreground">
            Gunakan label agar pesanan mudah ditemukan saat dilanjutkan.
          </p>
        </div>
        <div class="grid grid-cols-2 gap-2">
          <Button type="button" variant="outline" :disabled="holding" @click="showHoldForm = false">
            Batal
          </Button>
          <Button type="submit" :disabled="holding || cart.isEmpty">
            {{ holding ? 'Menyimpan…' : cart.activeOpenBillId ? 'Simpan Perubahan' : 'Tahan Pesanan' }}
          </Button>
        </div>
      </form>
    </BottomSheet>

    <BottomSheet v-model:open="showDiscardConfirm" title="Buang Open Bill?">
      <div class="space-y-5 p-5">
        <div class="flex gap-3">
          <div class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-destructive/10 text-destructive">
            <Trash2 class="size-5" />
          </div>
          <p class="text-sm leading-relaxed text-muted-foreground">
            Open Bill <span class="font-semibold text-foreground">{{ selectedDiscardBill?.open_bill_label ?? selectedDiscardBill?.number }}</span>
            beserta itemnya akan dibuang dan tidak dapat dilanjutkan lagi.
          </p>
        </div>
        <div class="grid grid-cols-2 gap-2">
          <Button type="button" variant="outline" :disabled="openBillBusyId !== null" @click="showDiscardConfirm = false">
            Batal
          </Button>
          <Button type="button" variant="destructive" :disabled="openBillBusyId !== null" @click="discardOpenBill">
            {{ openBillBusyId ? 'Membuang…' : 'Buang Open Bill' }}
          </Button>
        </div>
      </div>
    </BottomSheet>

    <Teleport to="body">
      <Transition name="fade">
        <div
          v-if="operationError"
          class="fixed inset-x-4 top-4 z-[70] mx-auto flex max-w-md items-start gap-3 rounded-2xl border border-destructive/30 bg-card p-3 shadow-lg"
          role="alert"
        >
          <p class="min-w-0 flex-1 text-sm leading-relaxed text-destructive">{{ operationError }}</p>
          <Button size="icon" variant="ghost" class="size-8 shrink-0" aria-label="Tutup pesan" @click="operationError = null">
            <X class="size-4" />
          </Button>
        </div>
      </Transition>
    </Teleport>

    <!-- Sukses -->
    <Teleport to="body">
      <Transition name="fade">
        <!-- Latar full-bleed, isinya yang di-cap max-w-md (pola BottomSheet).
             Kalau max-w-md dipasang di elemen fixed-nya sendiri, latarnya cuma
             selebar 448px dan layar di belakangnya nongol di kiri-kanan. -->
        <div
          v-if="success && lastResult"
          data-testid="success-overlay"
          class="fixed inset-0 z-[60] flex flex-col items-center justify-center bg-background p-6"
        >
          <div class="flex w-full max-w-md flex-col items-center gap-1">
            <div class="flex size-20 items-center justify-center rounded-full bg-success/15 text-success">
              <Check class="size-10" />
            </div>
            <p class="mt-4 text-lg font-bold">Transaksi Berhasil</p>
            <p class="text-sm text-muted-foreground">No. {{ lastResult.sale.number }}</p>
            <p v-if="evidenceQueued" class="mt-1 text-center text-xs text-warning">Bukti menunggu sinkronisasi. Foto tidak menyatakan dana sudah diterima; periksa aplikasi merchant.</p>
            <Button v-if="evidenceQueued" variant="outline" class="mt-2 w-full" @click="shareEvidence">Bagikan foto bukti secara manual</Button>
            <p v-if="evidenceWarning" role="alert" class="mt-1 text-center text-xs text-destructive">{{ evidenceWarning }}</p>

            <div class="mt-6 w-full space-y-2 rounded-2xl bg-muted/50 p-4">
              <div class="flex justify-between text-sm">
                <span class="text-muted-foreground">Total</span>
                <span class="font-semibold">{{ formatRupiah(lastResult.sale.total) }}</span>
              </div>
              <div class="flex justify-between text-sm">
                <span class="text-muted-foreground">Bayar</span>
                <span>{{ formatRupiah(lastResult.sale.paid) }}</span>
              </div>
              <div v-if="lastResult.sale.change_due > 0" class="flex justify-between text-sm">
                <span class="text-muted-foreground">Kembalian</span>
                <span class="font-semibold text-success">{{ formatRupiah(lastResult.sale.change_due) }}</span>
              </div>
            </div>

            <div class="mt-6 grid w-full grid-cols-2 gap-3">
              <Button variant="outline" class="gap-2" @click="printReceipt">
                <Printer class="size-4" /> Cetak Struk
              </Button>
              <Button class="gap-2" @click="newTransaction">
                <PlusCircle class="size-4" /> Transaksi Baru
              </Button>
            </div>
            <button class="mt-3 text-xs text-muted-foreground underline" @click="router.push('/transactions')">
              Lihat semua transaksi
            </button>
          </div>
        </div>
      </Transition>
    </Teleport>
  </div>
</template>

<style scoped>
.cartbar-enter-active,
.cartbar-leave-active {
  transition: opacity 0.2s ease, transform 0.2s ease;
}
.cartbar-enter-from,
.cartbar-leave-to {
  opacity: 0;
  transform: translateY(0.5rem);
}
.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.2s ease;
}
.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}
</style>
