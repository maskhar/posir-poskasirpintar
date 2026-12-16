<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import { ImageOff, Minus, Plus, Search, ShoppingCart, Trash2 } from '@lucide/vue'
import { Head } from '@inertiajs/vue3'
import Button from '@/Components/ui/Button.vue'
import Card from '@/Components/ui/Card.vue'
import Badge from '@/Components/ui/Badge.vue'
import Modal from '@/Components/ui/Modal.vue'
import EmptyState from '@/Components/ui/EmptyState.vue'
import { formatDateTime, formatRupiah } from '@/lib/utils'
import type { SharedProps } from '@/types'

interface Product { id: string; name: string; sku: string | null; price: number; stock: number; track_stock: boolean | number; image_url: string | null; modifier_groups: ModifierGroup[] }
interface ModifierOption { id: string; name: string; price_delta: number }
interface ModifierGroup { id: string; name: string; required: boolean; min_select: number; max_select: number; options: ModifierOption[] }
interface CheckoutItem { product_id?: string; manual_item?: { name: string; price: number }; qty: number; modifier_option_ids?: string[] }
interface PosReceipt {
  id: string
  number: string
  sold_at: number
  customer_name: string | null
  cashier_name: string | null
  subtotal: number
  discount: number
  tax: number
  discount_mode?: 'amount'|'percentage'
  discount_value?: number
  voucher_code?: string|null
  voucher_discount?: number
  tax_type?: string|null
  tax_rate_bps?: number
  rounding_amount?: number
  total: number
  paid: number
  change_due: number
  payment_method: string
  payment_allocations: Array<{ method: string; amount: number }>
  items: Array<{ name_snapshot: string; qty: number; price_snapshot: number; modifier_total_snapshot: number; line_total: number; origin: string; modifiers_snapshot: unknown }>
}
interface PosItem {
  key: string
  product_id: string | null
  manual_item: { name: string; price: number } | null
  name: string
  price: number
  qty: number
  modifier_option_ids: string[]
}

const props = withDefaults(defineProps<{
  store: { id: string | number; name: string }
  checkout_settings: { tax_enabled:boolean; tax_type:'ppn'|'pb1'; tax_rate_bps:number; rounding_enabled:boolean; rounding_unit:number; rounding_mode:'up'|'down'; payment_methods:Record<string,boolean> }
  active_vouchers: Array<{code:string;name:string;discount_type:'amount'|'percentage';discount_value:number;min_subtotal:number;max_discount:number|null}>
  products: Product[]
  active_session: null | { id: string; cashier_name: string | null; opening_cash: number; expected_cash: number; opened_at: number }
  device_session_active?: boolean | null
  recent_sessions: Array<{ id: string; cashier_name: string | null; opening_cash: number; opened_at: number; closed_at: number | null; status: string }>
}>(), { device_session_active: null })
const page = usePage<SharedProps>()
const posFlash = computed(() => page.props.flash as SharedProps['flash'] & { pos_receipt?: PosReceipt | null })

const query = ref('')
const cart = ref<PosItem[]>([])
const customerName = ref('')
const discountValue = ref(0)
const discountMode = ref<'amount'|'percentage'>('amount')
const voucherCode = ref('')
const defaultPayment = computed(() => ['cash','qris','transfer','edc'].find(method=>props.checkout_settings.payment_methods[method]) ?? 'cash')
const paymentRows = ref<Array<{ method: string; amount: number }>>([{ method: 'cash', amount: 0 }])
const openDialog = ref(false)
const closeDialog = ref(false)
const modifierDialog = ref(false)
const manualDialog = ref(false)
const zeroConfirmation = ref(false)
const receiptDialog = ref(false)
const receipt = ref<PosReceipt | null>(posFlash.value.pos_receipt ?? null)
const selectedProduct = ref<Product | null>(null)
const selectedOptions = ref<Record<string, string[]>>({})
const manualName = ref('')
const manualPrice = ref<number | null>(null)

const openForm = useForm({ opening_cash: 0, cashier_name: '', confirm_zero_opening: false })
const checkoutIdempotencyKey = ref(crypto.randomUUID())
const checkoutForm = useForm({
  cashier_session_id: '', customer_name: '', items: [] as CheckoutItem[],
  payment_allocations: [] as Array<{ method: string; amount: number }>, discount: 0, discount_mode:'amount' as 'amount'|'percentage', discount_value:0, voucher_code:'', idempotency_key: '',
})
const closeForm = useForm({ cashier_session_id: '', counted_cash: 0, confirm_close: true })

watch(() => posFlash.value.pos_receipt, (value) => {
  if (value) {
    receipt.value = value
    receiptDialog.value = true
  }
})

const visibleProducts = computed(() => {
  const needle = query.value.trim().toLocaleLowerCase()
  return props.products.filter((product) => !needle || `${product.name} ${product.sku ?? ''}`.toLocaleLowerCase().includes(needle))
})
const subtotal = computed(() => cart.value.reduce((sum, item) => sum + item.price * item.qty, 0))
function safePercent(amount:number, rate:number, denominator=100, halfUp=false): number { if (!Number.isSafeInteger(amount) || !Number.isSafeInteger(rate) || amount < 0 || rate < 0) return 0; const whole=Math.floor(amount/denominator)*rate; const remainder=(amount%denominator)*rate; return whole + Math.floor((remainder+(halfUp?denominator/2:0))/denominator) }
const manualDiscount = computed(() => discountMode.value === 'percentage' ? safePercent(subtotal.value, Math.min(100, Math.max(0, Number(discountValue.value)||0))) : Math.min(subtotal.value, Math.max(0, Number(discountValue.value)||0)))
const selectedVoucher = computed(() => props.active_vouchers.find(v => v.code.toUpperCase() === voucherCode.value.trim().toUpperCase()) ?? null)
const voucherDiscount = computed(() => { const v=selectedVoucher.value; if (!v || subtotal.value < v.min_subtotal) return 0; const base=Math.max(0,subtotal.value-manualDiscount.value); const raw=v.discount_type==='percentage'?safePercent(base,v.discount_value):Math.min(base,v.discount_value); return v.max_discount ? Math.min(raw,v.max_discount) : raw })
const netSubtotal = computed(() => Math.max(0, subtotal.value-manualDiscount.value-voucherDiscount.value))
const tax = computed(() => props.checkout_settings.tax_enabled ? safePercent(netSubtotal.value, props.checkout_settings.tax_rate_bps, 10000, true) : 0)
const rounding = computed(() => { if (!props.checkout_settings.rounding_enabled) return 0; const unit=props.checkout_settings.rounding_unit; const rem=(netSubtotal.value+tax.value)%unit; return !rem?0:props.checkout_settings.rounding_mode==='up'?unit-rem:-rem })
const total = computed(() => netSubtotal.value+tax.value+rounding.value)
const paid = computed(() => paymentRows.value.reduce((sum, row) => sum + Math.max(0, Number(row.amount) || 0), 0))
const changeDue = computed(() => Math.max(0, paid.value - total.value))
const cashPaid = computed(() => paymentRows.value.filter((row) => row.method === 'cash').reduce((sum, row) => sum + Math.max(0, Number(row.amount) || 0), 0))
const isOwner = computed(() => page.props.auth.current_store?.role === 'owner')
const deviceSessionBlocksWeb = computed(() => props.device_session_active === true)
const hasDuplicateMethods = computed(() => {
  const used = paymentRows.value.filter((row) => Number(row.amount) > 0).map((row) => row.method)
  return new Set(used).size !== used.length
})
watch(defaultPayment, (method) => { if (paymentRows.value.length === 1 && !props.checkout_settings.payment_methods[paymentRows.value[0].method]) paymentRows.value[0].method = method }, { immediate: true })
const canCheckout = computed(() => !!props.active_session && !deviceSessionBlocksWeb.value && cart.value.length > 0 && total.value > 0 && paid.value >= total.value && changeDue.value <= cashPaid.value && !hasDuplicateMethods.value)

watch(total, (value) => {
  if (paymentRows.value.length === 1 && paymentRows.value[0].method === 'cash') paymentRows.value[0].amount = value
})

function addProduct(product: Product) {
  if (checkoutForm.processing) return
  const currentQty = cart.value.filter((item) => item.product_id === product.id).reduce((sum, item) => sum + item.qty, 0)
  if (product.track_stock && currentQty >= product.stock) return
  const groups = product.modifier_groups.filter((group) => group.options.length)
  if (groups.length) {
    selectedProduct.value = product
    selectedOptions.value = {}
    modifierDialog.value = true
    return
  }
  addCatalogItem(product, [])
}

function addCatalogItem(product: Product, optionIds: string[]) {
  if (checkoutForm.processing) return
  const currentQty = cart.value.filter((item) => item.product_id === product.id).reduce((sum, item) => sum + item.qty, 0)
  if (product.track_stock && currentQty >= product.stock) return
  const optionPrice = product.modifier_groups.flatMap((group) => group.options).filter((option) => optionIds.includes(option.id)).reduce((sum, option) => sum + option.price_delta, 0)
  const key = `${product.id}:${optionIds.slice().sort().join(',')}`
  const existing = cart.value.find((item) => item.key === key)
  if (existing) existing.qty += 1
  else cart.value.push({ key, product_id: product.id, manual_item: null, name: product.name, price: product.price + optionPrice, qty: 1, modifier_option_ids: optionIds })
  modifierDialog.value = false
  selectedProduct.value = null
}

function confirmModifiers() {
  const product = selectedProduct.value
  if (!product) return
  const selected = Object.values(selectedOptions.value).flat()
  const invalid = product.modifier_groups.some((group) => {
    const count = selectedOptions.value[group.id]?.length ?? 0
    return group.required ? count < Math.max(1, group.min_select) || count > group.max_select : count > group.max_select
  })
  if (invalid) return
  addCatalogItem(product, selected)
}

function addManualItem() {
  if (checkoutForm.processing) return
  const name = manualName.value.trim()
  const price = Number(manualPrice.value)
  if (!name || !Number.isSafeInteger(price) || price < 1) return
  const key = `manual:${crypto.randomUUID()}`
  cart.value.push({ key, product_id: null, manual_item: { name, price }, name, price, qty: 1, modifier_option_ids: [] })
  manualDialog.value = false
  manualName.value = ''
  manualPrice.value = null
}

function updateQty(item: PosItem, amount: number) {
  if (checkoutForm.processing) return
  if (amount > 0 && item.product_id) {
    const product = props.products.find((row) => row.id === item.product_id)
    const currentQty = cart.value.filter((row) => row.product_id === item.product_id).reduce((sum, row) => sum + row.qty, 0)
    if (product?.track_stock && currentQty >= product.stock) return
  }
  item.qty += amount
  if (item.qty <= 0) cart.value = cart.value.filter((row) => row.key !== item.key)
}

function addPaymentRow() {
  if (checkoutForm.processing) return
  const method = ['cash', 'qris', 'transfer', 'edc'].find((value) => props.checkout_settings.payment_methods[value] && !paymentRows.value.some((row) => row.method === value))
  if (method) paymentRows.value.push({ method, amount: 0 })
}
function removePaymentRow(index: number) { if (!checkoutForm.processing && paymentRows.value.length > 1) paymentRows.value.splice(index, 1) }

function toggleModifier(group: ModifierGroup, optionId: string, checked: boolean) {
  const selected = selectedOptions.value[group.id] ?? []
  if (checked && selected.length >= group.max_select) return
  selectedOptions.value[group.id] = checked
    ? [...selected, optionId]
    : selected.filter((id) => id !== optionId)
}

function openRegister() {
  if (deviceSessionBlocksWeb.value) return
  if (Number(openForm.opening_cash) === 0 && !zeroConfirmation.value) {
    zeroConfirmation.value = true
    return
  }
  openForm.confirm_zero_opening = Number(openForm.opening_cash) === 0
  openForm.post(route('pos.sessions.open'), { preserveScroll: true, onSuccess: () => { openDialog.value = false; zeroConfirmation.value = false } })
}

function submitSale() {
  if (checkoutForm.processing || !canCheckout.value || !props.active_session || deviceSessionBlocksWeb.value) return
  checkoutForm.cashier_session_id = props.active_session.id
  checkoutForm.customer_name = customerName.value.trim()
  checkoutForm.items = cart.value.map((item) => ({
    ...(item.product_id ? { product_id: item.product_id } : { manual_item: item.manual_item! }),
    qty: item.qty,
    ...(item.modifier_option_ids.length ? { modifier_option_ids: item.modifier_option_ids } : {}),
  }))
  checkoutForm.payment_allocations = paymentRows.value.filter((row) => Number(row.amount) > 0).map((row) => ({ method: row.method, amount: Number(row.amount) }))
  checkoutForm.discount = manualDiscount.value + voucherDiscount.value
  checkoutForm.discount_mode = discountMode.value
  checkoutForm.discount_value = Number(discountValue.value) || 0
  checkoutForm.voucher_code = voucherCode.value.trim()
  checkoutForm.idempotency_key = checkoutIdempotencyKey.value
  checkoutForm.post(route('pos.checkout'), { preserveScroll: true, onSuccess: () => { cart.value = []; customerName.value = ''; discountValue.value = 0; voucherCode.value=''; paymentRows.value = [{ method: defaultPayment.value, amount: 0 }]; checkoutIdempotencyKey.value = crypto.randomUUID() } })
}

function closeRegister() {
  if (!props.active_session) return
  closeForm.cashier_session_id = props.active_session.id
  closeForm.post(route('pos.sessions.close'), { preserveScroll: true, onSuccess: () => { closeDialog.value = false } })
}

function printReceipt() { window.print() }
function dismissReceipt() { receiptDialog.value = false; receipt.value = null }
</script>

<template>
  <Head title="Kasir POSIR" />
  <div class="min-h-screen bg-surface">
    <header class="sticky top-0 z-20 flex h-14 items-center justify-between border-b border-border bg-surface-raised px-4"><a :href="route('dashboard')" class="text-sm font-semibold text-ink">← Dashboard</a><span class="text-sm text-ink-muted">{{ store.name }} · Kasir</span><div class="flex items-center gap-2"><Badge :tone="active_session?'success':'warning'">{{ active_session?'Sesi aktif':'Belum buka' }}</Badge><Button v-if="active_session" size="sm" variant="outline" @click="closeDialog=true">Tutup kasir</Button><Button v-else size="sm" :disabled="deviceSessionBlocksWeb" @click="openDialog=true">{{ deviceSessionBlocksWeb?'Sesi aktif di APK':'Buka kasir' }}</Button></div></header>
    <main class="p-3 sm:p-5">
    <div v-if="deviceSessionBlocksWeb && !active_session" role="status" class="mb-4 rounded-2xl border border-warning/40 bg-warning/5 p-4 text-sm text-ink">
      <p class="font-semibold">Sesi kasir sedang aktif di aplikasi Android.</p>
      <p class="mt-1 text-ink-muted">Kasir Web tidak bisa membuka sesi atau menerima transaksi sampai sesi Android ditutup. Ini mencegah sesi kasir tumpang tindih pada outlet ini.</p>
    </div>

    <div class="grid gap-4 xl:grid-cols-[minmax(0,1fr)_25rem]">
      <Card flush>
        <div class="flex items-center gap-3 border-b border-border p-4">
          <div class="relative min-w-0 flex-1">
            <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-ink-subtle" />
            <input v-model="query" type="search" placeholder="Cari produk atau SKU…" class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised pr-3 pl-9 text-sm text-ink focus:border-brand focus:outline-none" />
          </div>
          <Button variant="outline" size="sm" :disabled="!active_session || deviceSessionBlocksWeb || checkoutForm.processing" @click="manualDialog = true">Input manual</Button>
        </div>
        <EmptyState v-if="!visibleProducts.length" :icon="ShoppingCart" title="Produk tidak ditemukan" description="Ubah kata pencarian atau tambahkan item manual ke transaksi." />
        <ul v-else class="grid gap-px bg-border sm:grid-cols-2 xl:grid-cols-3">
          <li v-for="product in visibleProducts" :key="product.id" role="button" tabindex="0" class="relative flex min-h-28 cursor-pointer gap-3 bg-surface-raised p-3 focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand" :aria-label="`Tambah ${product.name} ke keranjang`" @click="addProduct(product)" @keydown.enter.prevent="addProduct(product)" @keydown.space.prevent="addProduct(product)">
            <img v-if="product.image_url" :src="product.image_url" :alt="product.name" class="size-16 shrink-0 rounded-xl object-cover" />
            <div v-else class="flex size-16 shrink-0 items-center justify-center rounded-xl bg-surface-sunken text-ink-subtle"><ImageOff class="size-5" /></div>
            <div class="min-w-0 flex-1">
              <p class="line-clamp-2 text-sm font-medium text-ink">{{ product.name }}</p>
              <p class="mt-1 text-xs text-ink-muted">{{ formatRupiah(product.price) }}</p>
              <p v-if="product.sku" class="mt-1 truncate text-[11px] text-ink-subtle">SKU {{ product.sku }}</p>
            </div>
          </li>
        </ul>
      </Card>

      <Card title="Keranjang" :description="active_session ? `Sesi dibuka ${formatDateTime(active_session.opened_at)}` : 'Buka kasir sebelum menerima transaksi'" flush>
        <div v-if="cart.length" class="max-h-[42vh] divide-y divide-border overflow-y-auto px-4">
          <div v-for="item in cart" :key="item.key" class="flex items-center gap-3 py-3">
            <div class="min-w-0 flex-1">
              <p class="truncate text-sm font-medium text-ink">{{ item.name }}</p>
              <Badge v-if="item.manual_item" tone="warning" class="mt-1">Input manual</Badge>
              <p class="mt-1 text-xs text-ink-muted">{{ formatRupiah(item.price) }} · {{ formatRupiah(item.price * item.qty) }}</p>
            </div>
            <div class="flex items-center gap-1">
              <Button variant="outline" size="icon" class="size-8" :disabled="checkoutForm.processing" :aria-label="`Kurangi ${item.name}`" @click="updateQty(item, -1)"><Minus class="size-3" /></Button>
              <span class="w-7 text-center text-sm tabular-nums">{{ item.qty }}</span>
              <Button variant="outline" size="icon" class="size-8" :disabled="checkoutForm.processing" :aria-label="`Tambah ${item.name}`" @click="updateQty(item, 1)"><Plus class="size-3" /></Button>
              <Button variant="ghost" size="icon" class="size-8 text-danger" :disabled="checkoutForm.processing" :aria-label="`Hapus ${item.name}`" @click="cart = cart.filter((row) => row.key !== item.key)"><Trash2 class="size-4" /></Button>
            </div>
          </div>
        </div>
        <p v-else class="p-5 text-center text-sm text-ink-muted">Keranjang masih kosong.</p>

        <div class="space-y-3 border-t border-border p-4">
          <label class="block space-y-1 text-xs font-medium text-ink"><span>Nama pelanggan (opsional)</span><input v-model="customerName" :disabled="checkoutForm.processing" maxlength="120" class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-sm focus:border-brand focus:outline-none" placeholder="Nama pemesan" /></label>
          <div class="grid grid-cols-[1fr_5rem_1fr] gap-2"><label class="space-y-1 text-xs font-medium text-ink"><span>Diskon</span><input v-model.number="discountValue" :disabled="checkoutForm.processing" type="number" min="0" :max="discountMode==='percentage'?100:undefined" class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-sm" /></label><label class="space-y-1 text-xs font-medium text-ink"><span>Jenis</span><select v-model="discountMode" class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised px-2 text-sm"><option value="amount">Rp</option><option value="percentage">%</option></select></label><label class="space-y-1 text-xs font-medium text-ink"><span>Voucher</span><input v-model="voucherCode" list="pos-vouchers" maxlength="64" class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised px-3 text-sm" placeholder="Kode voucher"><datalist id="pos-vouchers"><option v-for="v in active_vouchers" :key="v.code" :value="v.code">{{ v.name }}</option></datalist></label></div>
          <div class="space-y-2">
            <div v-for="(payment, index) in paymentRows" :key="index" class="flex gap-2">
              <select v-model="payment.method" :disabled="checkoutForm.processing" class="h-10 min-w-0 flex-1 rounded-xl border border-border-strong bg-surface-raised px-2 text-sm text-ink focus:border-brand focus:outline-none" :aria-label="`Metode pembayaran ${index + 1}`"><option v-for="(label,key) in {cash:'Tunai',qris:'QRIS',transfer:'Transfer',edc:'EDC'}" :key="key" :value="key" :disabled="!checkout_settings.payment_methods[key]">{{ label }}<template v-if="!checkout_settings.payment_methods[key]"> (Nonaktif)</template></option></select>
              <input v-model.number="payment.amount" :disabled="checkoutForm.processing" type="number" min="0" step="1" inputmode="numeric" class="h-10 w-32 rounded-xl border border-border-strong bg-surface-raised px-2 text-right text-sm text-ink focus:border-brand focus:outline-none" :aria-label="`Nominal pembayaran ${index + 1}`" />
              <Button v-if="paymentRows.length > 1" variant="ghost" size="icon" class="size-10" :disabled="checkoutForm.processing" :aria-label="`Hapus pembayaran ${index + 1}`" @click="removePaymentRow(index)"><Trash2 class="size-4" /></Button>
            </div>
            <Button variant="ghost" size="sm" :disabled="checkoutForm.processing" @click="addPaymentRow">Tambah metode pembayaran</Button>
          </div>
          <dl class="space-y-1 border-t border-border pt-3 text-sm">
            <div class="flex justify-between"><dt class="text-ink-muted">Subtotal</dt><dd class="tabular-nums">{{ formatRupiah(subtotal) }}</dd></div>
            <div v-if="manualDiscount" class="flex justify-between"><dt class="text-ink-muted">Diskon {{ discountMode==='percentage'?`(${discountValue}%)`:'' }}</dt><dd>-{{ formatRupiah(manualDiscount) }}</dd></div>
            <div v-if="voucherDiscount" class="flex justify-between"><dt class="text-ink-muted">Voucher {{ selectedVoucher?.code }}</dt><dd>-{{ formatRupiah(voucherDiscount) }}</dd></div>
            <div v-if="checkout_settings.tax_enabled" class="flex justify-between"><dt class="text-ink-muted">{{ checkout_settings.tax_type.toUpperCase() }} ({{ (checkout_settings.tax_rate_bps/100).toFixed(2) }}%)</dt><dd>{{ formatRupiah(tax) }}</dd></div>
            <div v-if="rounding" class="flex justify-between"><dt class="text-ink-muted">Pembulatan</dt><dd>{{ formatRupiah(rounding) }}</dd></div>
            <div class="flex justify-between"><dt class="text-ink-muted">Total</dt><dd class="font-semibold tabular-nums">{{ formatRupiah(total) }}</dd></div>
            <div class="flex justify-between"><dt class="text-ink-muted">Dibayar · kembalian</dt><dd class="tabular-nums">{{ formatRupiah(paid) }} · {{ formatRupiah(changeDue) }}</dd></div>
          </dl>
          <p v-if="checkoutForm.errors.items || checkoutForm.errors.payment_allocations" role="alert" class="text-xs text-danger">{{ checkoutForm.errors.items || checkoutForm.errors.payment_allocations }}</p>
          <Button class="w-full" :disabled="!canCheckout || checkoutForm.processing" @click="submitSale">{{ checkoutForm.processing ? 'Memproses…' : 'Bayar & simpan transaksi' }}</Button>
        </div>
      </Card>
    </div>

    <Modal v-model:open="openDialog" title="Buka sesi kasir">
      <form class="space-y-4" @submit.prevent="openRegister">
        <p class="text-sm text-ink-muted">Masukkan uang tunai awal di laci. Transaksi hanya bisa dibuat dalam sesi aktif.</p>
        <label v-if="isOwner" class="block space-y-1 text-sm font-medium text-ink"><span>Nama kasir bertugas *</span><input v-model="openForm.cashier_name" required maxlength="120" class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised px-3 focus:border-brand focus:outline-none" /></label>
        <label class="block space-y-1 text-sm font-medium text-ink"><span>Modal awal (Rp)</span><input v-model.number="openForm.opening_cash" type="number" min="0" step="1" required class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised px-3 focus:border-brand focus:outline-none" /></label>
        <p v-if="zeroConfirmation" role="alert" class="rounded-xl border border-warning/30 bg-warning/5 p-3 text-sm text-ink">Modal awal Rp0. Yakin membuka kasir tanpa uang tunai di laci?</p>
        <p v-if="openForm.errors.opening_cash || openForm.errors.cashier_name" role="alert" class="text-xs text-danger">{{ openForm.errors.opening_cash || openForm.errors.cashier_name }}</p>
        <div class="flex justify-end gap-2"><Button variant="ghost" @click="openDialog = false; zeroConfirmation = false">Batal</Button><Button type="submit" :disabled="openForm.processing">{{ zeroConfirmation ? 'Ya, buka dengan Rp0' : 'Buka kasir' }}</Button></div>
      </form>
    </Modal>

    <Modal v-model:open="closeDialog" title="Tutup sesi kasir">
      <form class="space-y-4" @submit.prevent="closeRegister">
        <p class="text-sm text-ink-muted">Periksa uang fisik di laci, lalu masukkan total kas terhitung. Sistem menyimpan selisih untuk laporan sesi.</p>
        <p class="rounded-xl bg-surface-sunken p-3 text-sm">Modal awal: <strong>{{ formatRupiah(active_session?.opening_cash ?? 0) }}</strong></p>
        <p class="rounded-xl bg-surface-sunken p-3 text-sm">Kas yang diharapkan: <strong>{{ formatRupiah(active_session?.expected_cash ?? 0) }}</strong></p>
        <label class="block space-y-1 text-sm font-medium text-ink"><span>Kas terhitung di laci (Rp)</span><input v-model.number="closeForm.counted_cash" type="number" min="0" step="1" required class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised px-3 focus:border-brand focus:outline-none" /></label>
        <p v-if="closeForm.errors.counted_cash" role="alert" class="text-xs text-danger">{{ closeForm.errors.counted_cash }}</p>
        <div class="flex justify-end gap-2"><Button variant="ghost" @click="closeDialog = false">Batal</Button><Button type="submit" variant="danger" :disabled="closeForm.processing">Konfirmasi tutup kasir</Button></div>
      </form>
    </Modal>

    <Modal v-model:open="modifierDialog" title="Pilih variasi">
      <div class="space-y-4">
        <p class="text-sm font-medium text-ink">{{ selectedProduct?.name }}</p>
        <fieldset v-for="group in (selectedProduct?.modifier_groups ?? [])" :key="group.id" class="space-y-2">
          <legend class="text-sm font-medium text-ink">{{ group.name }} <span class="text-xs text-ink-muted">{{ group.required ? 'Wajib' : 'Opsional' }}</span></legend>
          <label v-for="option in group.options" :key="option.id" class="flex items-center gap-2 rounded-lg border border-border p-2 text-sm text-ink">
            <input type="checkbox" :checked="selectedOptions[group.id]?.includes(option.id) ?? false" :disabled="!(selectedOptions[group.id]?.includes(option.id) ?? false) && (selectedOptions[group.id]?.length ?? 0) >= group.max_select" class="accent-brand" @change="toggleModifier(group, option.id, ($event.target as HTMLInputElement).checked)" />
            <span class="flex-1">{{ option.name }}</span><span class="text-xs text-ink-muted">{{ option.price_delta ? `+${formatRupiah(option.price_delta)}` : '' }}</span>
          </label>
          <p class="text-xs text-ink-subtle">Pilih {{ group.required ? `minimal ${Math.max(1, group.min_select)}` : 'hingga' }} {{ group.max_select }} opsi.</p>
        </fieldset>
        <div class="flex justify-end gap-2"><Button variant="ghost" @click="modifierDialog = false">Batal</Button><Button @click="confirmModifiers">Tambah ke keranjang</Button></div>
      </div>
    </Modal>

    <Modal v-model:open="manualDialog" title="Input item manual">
      <form class="space-y-4" @submit.prevent="addManualItem">
        <p class="text-sm text-ink-muted">Item manual baru menjadi produk katalog setelah transaksi berhasil dibayar. Jika keranjang dibatalkan, produk tidak disimpan.</p>
        <label class="block space-y-1 text-sm font-medium text-ink"><span>Nama item</span><input v-model="manualName" required maxlength="120" placeholder="Contoh: Nasi Goreng Putih" class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised px-3 focus:border-brand focus:outline-none" /></label>
        <label class="block space-y-1 text-sm font-medium text-ink"><span>Harga (Rp)</span><input v-model.number="manualPrice" type="number" min="1" step="1" required class="h-10 w-full rounded-xl border border-border-strong bg-surface-raised px-3 focus:border-brand focus:outline-none" /></label>
        <div class="flex justify-end gap-2"><Button variant="ghost" @click="manualDialog = false">Batal</Button><Button type="submit" :disabled="!active_session || checkoutForm.processing">Tambah ke keranjang</Button></div>
      </form>
    </Modal>

    <Modal v-model:open="receiptDialog" title="Struk transaksi">
      <section v-if="receipt" id="posir-receipt" class="mx-auto max-w-sm space-y-3 font-mono text-xs text-ink">
        <header class="border-b border-dashed border-border pb-3 text-center">
          <h2 class="text-base font-bold">{{ store.name }}</h2>
          <p>Struk transaksi</p>
          <p>{{ formatDateTime(receipt.sold_at) }}</p>
        </header>
        <dl class="space-y-1 border-b border-dashed border-border pb-3">
          <div class="flex justify-between gap-3"><dt>No. transaksi</dt><dd class="text-right">{{ receipt.number }}</dd></div>
          <div class="flex justify-between gap-3"><dt>Kasir</dt><dd class="text-right">{{ receipt.cashier_name || '—' }}</dd></div>
          <div v-if="receipt.customer_name" class="flex justify-between gap-3"><dt>Pelanggan</dt><dd class="text-right">{{ receipt.customer_name }}</dd></div>
        </dl>
        <ul class="space-y-2 border-b border-dashed border-border pb-3">
          <li v-for="(item, index) in receipt.items" :key="`${item.name_snapshot}-${index}`">
            <div class="flex justify-between gap-3"><span>{{ item.name_snapshot }} <span v-if="item.origin === 'manual'">(Manual)</span></span><span>{{ item.qty }} × {{ formatRupiah(item.price_snapshot + item.modifier_total_snapshot) }}</span></div>
            <p v-if="item.modifiers_snapshot" class="text-[10px] text-ink-muted">Variasi dipilih</p>
            <p class="text-right">{{ formatRupiah(item.line_total) }}</p>
          </li>
        </ul>
        <dl class="space-y-1 border-b border-dashed border-border pb-3">
          <div class="flex justify-between"><dt>Subtotal</dt><dd>{{ formatRupiah(receipt.subtotal) }}</dd></div>
          <div v-if="receipt.discount && receipt.discount > (receipt.voucher_discount ?? 0)" class="flex justify-between"><dt>Diskon {{ receipt.discount_mode==='percentage'?`(${receipt.discount_value}%)`:'' }}</dt><dd>−{{ formatRupiah(receipt.discount-(receipt.voucher_discount??0)) }}</dd></div>
          <div v-if="receipt.voucher_code" class="flex justify-between"><dt>Voucher {{ receipt.voucher_code }}</dt><dd>−{{ formatRupiah(receipt.voucher_discount??0) }}</dd></div>
          <div v-if="receipt.tax" class="flex justify-between"><dt>{{ receipt.tax_type?.toUpperCase() ?? 'Pajak' }} <span v-if="receipt.tax_rate_bps">({{ (receipt.tax_rate_bps/100).toFixed(2) }}%)</span></dt><dd>{{ formatRupiah(receipt.tax) }}</dd></div>
          <div v-if="receipt.rounding_amount" class="flex justify-between"><dt>Pembulatan</dt><dd>{{ formatRupiah(receipt.rounding_amount) }}</dd></div>
          <div class="flex justify-between text-sm font-bold"><dt>Total</dt><dd>{{ formatRupiah(receipt.total) }}</dd></div>
        </dl>
        <dl class="space-y-1 border-b border-dashed border-border pb-3">
          <div v-for="allocation in receipt.payment_allocations" :key="allocation.method" class="flex justify-between"><dt>{{ allocation.method.toUpperCase() }}</dt><dd>{{ formatRupiah(allocation.amount) }}</dd></div>
          <div class="flex justify-between"><dt>Dibayar</dt><dd>{{ formatRupiah(receipt.paid) }}</dd></div>
          <div v-if="receipt.change_due" class="flex justify-between"><dt>Kembalian</dt><dd>{{ formatRupiah(receipt.change_due) }}</dd></div>
        </dl>
        <p class="text-center">Terima kasih</p>
      </section>
      <template #footer>
        <Button variant="ghost" size="sm" @click="dismissReceipt">Kembali ke kasir</Button>
        <Button size="sm" @click="printReceipt">Cetak struk</Button>
      </template>
    </Modal>
    </main>
  </div>
</template>

<style>
@media print {
  body * { visibility: hidden !important; }
  #posir-receipt, #posir-receipt * { visibility: visible !important; }
  #posir-receipt { position: fixed; inset: 0 auto auto 0; width: 80mm; max-width: 80mm; margin: 0; padding: 4mm; background: #fff; color: #000; font-size: 10pt; }
}
</style>
