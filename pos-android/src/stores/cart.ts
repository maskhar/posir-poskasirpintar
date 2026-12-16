import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import type { ModifierSnapshotItem, Product } from '@/db/types'
import { uuid } from '@/lib/uuid'
import { useSettingsStore } from '@/stores/settings'
import { computeCheckoutAmounts, type CheckoutAmounts } from '@/services/checkoutRules'

export interface CartLine {
  lineId: string
  productId: string
  name: string
  price: number // snapshot harga jual (minor units)
  modifiers: ModifierSnapshotItem[]
  modifierTotal: number
  qty: number
  discount: number // diskon nominal per item baris
  description: string
  image_path: string | null
  track_stock: number
  stock: number
  /** Temporary POS row; promoted to catalog only inside a successful checkout transaction. */
  isManual?: boolean
}

export interface CartSnapshot {
  readonly lines: readonly CartLine[]
  readonly discount: number
  readonly customerName?: string
  readonly discountMode?: 'amount' | 'percentage'
  readonly discountValue?: number
  readonly voucherCode?: string | null
}

export interface ActiveOpenBill {
  readonly id: string
  readonly label: string | null
}

export interface OpenBillCartState {
  readonly bill: ActiveOpenBill
  readonly snapshot: CartSnapshot
}

export const useCartStore = defineStore('cart', () => {
  const lines = ref<CartLine[]>([])
  const discount = ref(0)
  const activeOpenBillId = ref<string | null>(null)
  const activeOpenBillLabel = ref<string | null>(null)
  const customerName = ref('')
  const settings = useSettingsStore()
  const discountMode = ref<'amount' | 'percentage'>('amount')
  const discountValue = ref(0)
  const voucherCode = ref<string | null>(null)

  const count = computed(() => lines.value.reduce((s, l) => s + l.qty, 0))
  const subtotal = computed(() => lines.value.reduce((s, l) => s + (l.price + l.modifierTotal) * l.qty, 0))
  const checkoutAmounts = computed<CheckoutAmounts>(() => {
    try {
      return computeCheckoutAmounts(lines.value, {
        mode: discountMode.value, value: Number(discountValue.value),
        voucher: settings.activeVouchers.find((voucher) => voucher.code === voucherCode.value) ?? null,
      }, settings.checkoutSettings)
    } catch {
      return { subtotal: subtotal.value, discount: 0, voucherDiscount: 0, tax: 0, totalBeforeRounding: subtotal.value, roundingAmount: 0, total: subtotal.value, discountMode: discountMode.value, discountValue: 0, voucherCode: null, taxType: null, taxRateBps: 0 }
    }
  })
  const total = computed(() => checkoutAmounts.value.total)
  const isEmpty = computed(() => lines.value.length === 0)

  /** Batas qty: kalau produk track_stock, gak boleh lebih dari stok. */
  function maxQty(line: CartLine): number {
    if (!line.track_stock) return Infinity
    const otherQty = lines.value.reduce((sum, candidate) => candidate.productId === line.productId && candidate.lineId !== line.lineId ? sum + candidate.qty : sum, 0)
    return Math.max(0, line.stock - otherQty)
  }

  function find(productId: string, modifiers: readonly ModifierSnapshotItem[] = []) {
    const ids = modifiers.map((modifier) => modifier.option_id).sort().join(',')
    return lines.value.find((l) => l.productId === productId && l.modifiers.map((modifier) => modifier.option_id).sort().join(',') === ids)
  }

  function add(p: Product, modifiers: readonly ModifierSnapshotItem[] = []) {
    const existing = find(p.id, modifiers)
    if (existing) {
      if (existing.qty < maxQty(existing)) existing.qty++
      return
    }
    if (p.track_stock && p.stock <= 0) return // habis
    lines.value.push({
      lineId: `${p.id}:${modifiers.map((modifier) => modifier.option_id).sort().join(',')}`,
      productId: p.id,
      name: p.name,
      price: p.price,
      modifiers: [...modifiers],
      modifierTotal: modifiers.reduce((sum, modifier) => sum + modifier.price_delta, 0),
      qty: 1,
      discount: 0,
      description: '',
      image_path: p.image_path,
      track_stock: p.track_stock,
      stock: p.stock,
    })
  }

  function addManual(name: string, price: number) {
    const cleanName = name.trim()
    if (!cleanName || !Number.isSafeInteger(price) || price < 0) return false
    const id = `manual:${uuid()}`
    lines.value.push({
      lineId: id,
      productId: id,
      name: cleanName,
      price,
      modifiers: [],
      modifierTotal: 0,
      qty: 1,
      discount: 0,
      description: '',
      image_path: null,
      track_stock: 0,
      stock: 0,
      isManual: true,
    })
    return true
  }

  function edit(productId: string, qty: number, lineDiscount: number, description: string, lineId?: string) {
    const line = lineId ? lines.value.find((item) => item.lineId === lineId) : find(productId)
    if (!line || !Number.isSafeInteger(qty) || qty < 1 || qty > maxQty(line) ||
      !Number.isSafeInteger(lineDiscount) || lineDiscount < 0 || lineDiscount > (line.price + line.modifierTotal) * qty) return false
    line.qty = qty
    line.discount = lineDiscount
    line.description = description.trim()
    return true
  }

  function inc(productId: string, lineId?: string) {
    const l = lineId ? lines.value.find((line) => line.lineId === lineId) : find(productId)
    if (l && l.qty < maxQty(l)) l.qty++
  }

  function dec(productId: string, lineId?: string) {
    const l = lineId ? lines.value.find((line) => line.lineId === lineId) : find(productId)
    if (!l) return
    l.qty--
    if (l.qty <= 0) remove(productId, lineId)
  }

  function remove(productId: string, lineId?: string) {
    lines.value = lines.value.filter((l) => lineId ? l.lineId !== lineId : l.productId !== productId)
  }

  function clear() {
    lines.value = []
    discount.value = 0
    discountMode.value = 'amount'
    discountValue.value = 0
    voucherCode.value = null
    activeOpenBillId.value = null
    activeOpenBillLabel.value = null
    customerName.value = ''
  }

  function snapshot(): CartSnapshot {
    return {
      lines: lines.value.map((line) => ({ ...line, modifiers: line.modifiers.map((modifier) => ({ ...modifier })) })),
      discount: discount.value,
      customerName: customerName.value,
      discountMode: discountMode.value,
      discountValue: discountValue.value,
      voucherCode: voucherCode.value,
    }
  }

  function restore(next: CartSnapshot) {
    lines.value = next.lines.map((line) => ({ ...line, lineId: line.lineId ?? `${line.productId}:`, modifiers: line.modifiers ?? [], modifierTotal: line.modifierTotal ?? 0, discount: line.discount ?? 0, description: line.description ?? '' }))
    discount.value = next.discount
    customerName.value = next.customerName ?? ''
    discountMode.value = next.discountMode ?? 'amount'
    discountValue.value = next.discountValue ?? next.discount
    voucherCode.value = next.voucherCode ?? null
  }

  function markOpenBill(bill: ActiveOpenBill) {
    activeOpenBillId.value = bill.id
    activeOpenBillLabel.value = bill.label
  }

  function loadOpenBill(next: OpenBillCartState) {
    restore(next.snapshot)
    markOpenBill(next.bill)
  }

  function markOpenBillCustomer(name: string | null | undefined) {
    customerName.value = name?.trim() ?? ''
  }

  return {
    lines,
    discount,
    discountMode,
    discountValue,
    voucherCode,
    activeOpenBillId,
    activeOpenBillLabel,
    customerName,
    count,
    subtotal,
    total,
    checkoutAmounts,
    isEmpty,
    maxQty,
    find,
    add,
    addManual,
    edit,
    inc,
    dec,
    remove,
    clear,
    snapshot,
    restore,
    markOpenBill,
    loadOpenBill,
    markOpenBillCustomer,
  }
})
