export const OFFLINE_STOCK_BLOCK_MESSAGE = 'Stok habis untuk transaksi offline'
export const CHECKOUT_LEASE_MS = 60 * 60 * 1000
export const PAYMENT_EVIDENCE_MAX_BYTES = 4 * 1024 * 1024

export interface CheckoutRuleSettings {
  tax_enabled: boolean
  tax_type: 'ppn' | 'pb1'
  tax_rate_bps: number
  rounding_enabled: boolean
  rounding_unit: 10 | 100
  rounding_mode: 'up' | 'down'
  payment_methods?: { cash: boolean; qris: boolean; transfer: boolean; edc: boolean }
}

export interface CheckoutDiscount {
  mode: 'amount' | 'percentage'
  value: number
  voucher?: { code: string; discount_type: 'amount' | 'percentage'; discount_value: number; min_subtotal: number; max_discount: number | null; starts_at?: number | null; ends_at?: number | null; active?: boolean } | null
}

export interface CheckoutAmounts {
  subtotal: number
  discount: number
  voucherDiscount: number
  tax: number
  totalBeforeRounding: number
  roundingAmount: number
  total: number
  discountMode: 'amount' | 'percentage'
  discountValue: number
  voucherCode: string | null
  taxType: 'ppn' | 'pb1' | null
  taxRateBps: number
}

function percentage(amount: number, rate: number, denominator = 100, halfUp = false): number {
  if (!Number.isSafeInteger(amount) || !Number.isSafeInteger(rate) || amount < 0 || rate < 0 || rate > denominator) {
    throw new Error('Persentase atau nominal tidak valid')
  }
  const whole = Math.floor(amount / denominator) * rate
  const fraction = (amount % denominator) * rate
  const result = whole + Math.floor((fraction + (halfUp ? Math.floor(denominator / 2) : 0)) / denominator)
  if (!Number.isSafeInteger(result)) throw new Error('Nominal transaksi terlalu besar untuk dihitung dengan aman.')
  return result
}

export function computeCheckoutAmounts(
  lines: readonly { price: number; qty: number; discount?: number; modifierTotal?: number; modifiers?: readonly ModifierSnapshotItem[] }[],
  discount: CheckoutDiscount,
  settings: CheckoutRuleSettings,
): CheckoutAmounts {
  if (!lines.length) return { subtotal: 0, discount: 0, voucherDiscount: 0, tax: 0, totalBeforeRounding: 0, roundingAmount: 0, total: 0, discountMode: discount.mode, discountValue: discount.value, voucherCode: null, taxType: settings.tax_enabled ? settings.tax_type : null, taxRateBps: settings.tax_enabled ? settings.tax_rate_bps : 0 }
  const base = computeReceiptSaleAmounts(lines, 0)
  const mode = discount.mode
  if (!Number.isSafeInteger(discount.value) || discount.value < 0 || (mode === 'percentage' && discount.value > 100)) throw new Error('Diskon tidak valid')
  const discountBase = base.total
  const rawDiscount = mode === 'percentage' ? percentage(discountBase, discount.value) : discount.value
  const discountAmount = Math.min(rawDiscount, discountBase)
  const afterDiscount = discountBase - discountAmount
  const candidate = discount.voucher ?? null
  const now = Date.now()
  const voucher = candidate && candidate.active !== false
    && (candidate.starts_at == null || candidate.starts_at <= now)
    && (candidate.ends_at == null || candidate.ends_at >= now) ? candidate : null
  const eligibleVoucher = voucher && discountBase >= voucher.min_subtotal ? voucher : null
  const voucherRaw = eligibleVoucher
    ? eligibleVoucher.discount_type === 'percentage'
      ? percentage(afterDiscount, eligibleVoucher.discount_value)
      : eligibleVoucher.discount_value
    : 0
  const voucherDiscount = Math.min(afterDiscount, eligibleVoucher?.max_discount == null ? voucherRaw : Math.min(voucherRaw, eligibleVoucher.max_discount))
  const taxable = afterDiscount - voucherDiscount
  const taxRateBps = settings.tax_enabled ? settings.tax_rate_bps : 0
  const tax = settings.tax_enabled ? percentage(taxable, taxRateBps, 10000, true) : 0
  const totalBeforeRounding = taxable + tax
  let total = totalBeforeRounding
  if (settings.rounding_enabled && total > 0) {
    const unit = settings.rounding_unit
    total = settings.rounding_mode === 'up' ? Math.ceil(total / unit) * unit : Math.floor(total / unit) * unit
  }
  if (![tax, totalBeforeRounding, total].every(Number.isSafeInteger)) throw new Error('Nominal transaksi terlalu besar untuk dihitung dengan aman.')
  return {
    subtotal: base.subtotal,
    discount: discountAmount + voucherDiscount,
    voucherDiscount,
    tax,
    totalBeforeRounding,
    roundingAmount: total - totalBeforeRounding,
    total,
    discountMode: mode,
    discountValue: discount.value,
    voucherCode: eligibleVoucher?.code ?? null,
    taxType: settings.tax_enabled ? settings.tax_type : null,
    taxRateBps,
  }
}

export function hasCashierSession(sessionId: string | null | undefined): boolean {
  return typeof sessionId === 'string' && sessionId.trim().length > 0
}

export function isLeaseFresh(
  savedBootCount: number,
  savedElapsedMs: number,
  currentBootCount: number,
  currentElapsedMs: number,
  maxAgeMs = CHECKOUT_LEASE_MS,
): boolean {
  return Number.isSafeInteger(savedBootCount)
    && Number.isSafeInteger(currentBootCount)
    && Number.isFinite(savedElapsedMs)
    && Number.isFinite(currentElapsedMs)
    && savedBootCount === currentBootCount
    && currentElapsedMs >= savedElapsedMs
    && currentElapsedMs - savedElapsedMs < maxAgeMs
}

export function shouldBlockOfflineStock(tracked: boolean, stock: number): boolean {
  return tracked && stock <= 2
}

export function computeReceiptSaleAmounts(
  lines: readonly { price: number; qty: number; discount?: number; modifierTotal?: number; modifiers?: readonly ModifierSnapshotItem[] }[],
  requestedDiscount = 0,
): { subtotal: number; discount: number; total: number } {
  if (!lines.length) throw new Error('Keranjang kosong')
  let gross = 0
  let lineDiscount = 0
  for (const line of lines) {
    if (!Number.isSafeInteger(line.price) || line.price < 0 || !Number.isSafeInteger(line.qty) || line.qty <= 0) {
      throw new Error('Baris keranjang tidak valid')
    }
    const discount = line.discount ?? 0
    const modifierTotal = line.modifierTotal ?? 0
    if (!Number.isSafeInteger(modifierTotal) || modifierTotal < 0) throw new Error('Nominal variasi tidak valid')
    const selections = line.modifiers ?? []
    const selectionTotal = selections.reduce((sum, item) => sum + item.price_delta, 0)
    if (!Number.isSafeInteger(selectionTotal) || selectionTotal !== modifierTotal
      || new Set(selections.map((item) => item.option_id)).size !== selections.length
      || selections.some((item) => !item.option_id || !item.group_id || !Number.isSafeInteger(item.price_delta))) {
      throw new Error('Snapshot variasi tidak valid')
    }
    const grossLine = (line.price + modifierTotal) * line.qty
    if (!Number.isSafeInteger(grossLine) || !Number.isSafeInteger(discount) || discount < 0 || discount > grossLine) {
      throw new Error('Diskon item tidak valid')
    }
    gross += grossLine
    lineDiscount += discount
  }
  if (!Number.isSafeInteger(requestedDiscount) || requestedDiscount < 0 || !Number.isSafeInteger(gross) || !Number.isSafeInteger(lineDiscount)) {
    throw new Error('Diskon tidak valid')
  }
  const subtotal = gross - lineDiscount
  const discount = Math.min(requestedDiscount, subtotal)
  return { subtotal, discount, total: subtotal - discount }
}

export type EvidenceMethod = 'qris' | 'transfer' | 'edc'

export function validateEvidenceMetadata(input: {
  mime: string
  size: number
  amount: number
  saleTotal: number
  paymentMethod: string
  saleMethod: string
}): string | null {
  if (!['image/jpeg', 'image/png', 'image/webp'].includes(input.mime)) return 'Unsupported evidence image type.'
  if (!Number.isSafeInteger(input.size) || input.size <= 0 || input.size > PAYMENT_EVIDENCE_MAX_BYTES) return 'Evidence image exceeds 4 MiB or is empty.'
  if (!['qris', 'transfer', 'edc'].includes(input.paymentMethod)) return 'Unsupported evidence payment method.'
  if (!Number.isSafeInteger(input.amount) || input.amount !== input.saleTotal) return 'Evidence amount must equal sale total.'
  if (input.paymentMethod !== input.saleMethod) return 'Evidence method must match sale payment method.'
  return null
}
import type { ModifierSnapshotItem } from '@/db/types'

