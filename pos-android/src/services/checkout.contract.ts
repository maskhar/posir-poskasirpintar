import type { ModifierSnapshotItem, PaymentAllocation, Sale, SaleItem } from '@/db/types'
import { computeCheckoutAmounts, computeReceiptSaleAmounts, hasCashierSession, type CheckoutRuleSettings } from '@/services/checkoutRules'

export interface CheckoutLine {
  readonly productId: string | null
  readonly isManual?: boolean
  readonly name: string
  readonly price: number
  readonly modifiers?: readonly ModifierSnapshotItem[]
  readonly modifierTotal?: number
  readonly qty: number
  readonly discount?: number
  readonly description?: string
}

export interface PaymentEvidenceInput {
  readonly photo: Blob
  readonly paymentMethod?: 'qris' | 'transfer' | 'edc'
  readonly amount?: number
  readonly storeId: string
  readonly deviceId: string
  readonly merchantReference?: string
}

export interface PaymentInput {
  readonly lines: readonly CheckoutLine[]
  readonly paid: number
  readonly paymentMethod: string
  readonly paymentAllocations?: readonly PaymentAllocation[]
  readonly discount?: number
  readonly checkoutPricing?: { discountMode: 'amount' | 'percentage'; discountValue: number; voucherCode?: string | null; settings: CheckoutRuleSettings; vouchers?: readonly { code: string; discount_type: 'amount' | 'percentage'; discount_value: number; min_subtotal: number; max_discount: number | null }[] }
  readonly sessionId?: string | null
  readonly customerName?: string | null
  readonly evidence?: PaymentEvidenceInput
}

export interface CheckoutInput extends PaymentInput {
  readonly devicePrefix: string
}

export interface OpenBillAccessInput {
  readonly saleId: string
  readonly deviceId: string
}

export interface OpenBillLabelInput {
  readonly label?: string | null
  readonly note?: string | null
  readonly customerName?: string | null
}

export interface HoldOpenBillInput extends OpenBillLabelInput {
  readonly lines: readonly CheckoutLine[]
  readonly discount?: number
  readonly checkoutPricing?: PaymentInput['checkoutPricing']
  readonly devicePrefix: string
  readonly deviceId: string
}

export interface ReholdOpenBillInput extends OpenBillAccessInput, OpenBillLabelInput {
  readonly lines: readonly CheckoutLine[]
  readonly discount?: number
  readonly checkoutPricing?: PaymentInput['checkoutPricing']
}

export interface CompleteOpenBillInput extends PaymentInput, OpenBillAccessInput {}

export interface CheckoutResult {
  readonly sale: Sale
  readonly items: SaleItem[]
}

export interface SaleAmounts {
  readonly subtotal: number
  readonly discount: number
  readonly total: number
  readonly voucherDiscount?: number
  readonly tax?: number
  readonly roundingAmount?: number
  readonly discountMode?: 'amount' | 'percentage'
  readonly discountValue?: number
  readonly voucherCode?: string | null
  readonly taxType?: 'ppn' | 'pb1' | null
  readonly taxRateBps?: number
}

export type CheckoutErrorDetail =
  | { readonly kind: 'empty-cart' }
  | { readonly kind: 'invalid-input'; readonly reason: string }
  | { readonly kind: 'session-required' }
  | { readonly kind: 'sale-not-found'; readonly saleId: string }
  | { readonly kind: 'sale-not-open'; readonly saleId: string }
  | { readonly kind: 'foreign-device'; readonly saleId: string }
  | { readonly kind: 'product-missing'; readonly productId: string }
  | { readonly kind: 'product-deleted'; readonly productId: string }
  | { readonly kind: 'product-inactive'; readonly productId: string }
  | {
      readonly kind: 'insufficient-stock'
      readonly productId: string
      readonly requested: number
      readonly available: number
    }

export class CheckoutError extends Error {
  readonly name = 'CheckoutError'
  readonly kind: CheckoutErrorDetail['kind']
  readonly detail: CheckoutErrorDetail

  constructor(detail: CheckoutErrorDetail) {
    super(checkoutErrorMessage(detail))
    this.detail = detail
    this.kind = detail.kind
  }
}

function checkoutErrorMessage(detail: CheckoutErrorDetail): string {
  switch (detail.kind) {
    case 'empty-cart':
      return 'Keranjang kosong'
    case 'invalid-input':
      return detail.reason
    case 'session-required':
      return 'Buka sesi kasir sebelum menerima pembayaran.'
    case 'sale-not-found':
      return `Open Bill ${detail.saleId} tidak ditemukan`
    case 'sale-not-open':
      return `Open Bill ${detail.saleId} sudah tidak aktif`
    case 'foreign-device':
      return `Perangkat ini tidak dapat mengubah Open Bill ${detail.saleId}`
    case 'product-missing':
      return `Produk ${detail.productId} tidak ditemukan`
    case 'product-deleted':
      return `Produk ${detail.productId} sudah dihapus`
    case 'product-inactive':
      return `Produk ${detail.productId} tidak aktif`
    case 'insufficient-stock':
      return `Stok produk ${detail.productId} tidak cukup (${detail.available}/${detail.requested})`
    default:
      return assertNever(detail)
  }
}

function assertNever(value: never): never {
  throw new CheckoutError({
    kind: 'invalid-input',
    reason: `Checkout state tidak dikenal: ${JSON.stringify(value)}`,
  })
}

export function saleAmounts(
  lines: readonly CheckoutLine[],
  requestedDiscount: number | undefined,
  checkoutPricing?: PaymentInput['checkoutPricing'],
): SaleAmounts {
  if (lines.length === 0) throw new CheckoutError({ kind: 'empty-cart' })
  for (const line of lines) {
    if (line.isManual) {
      if (!line.name.trim()) throw new CheckoutError({ kind: 'invalid-input', reason: 'Nama item manual wajib diisi.' })
      continue
    }
    if (!line.productId || line.productId.trim().length === 0) {
      throw new CheckoutError({ kind: 'invalid-input', reason: 'Baris keranjang tidak valid' })
    }
  }
  try {
    if (checkoutPricing) {
      const voucher = checkoutPricing.vouchers?.find((item) => item.code === checkoutPricing.voucherCode) ?? null
      return computeCheckoutAmounts(lines, { mode: checkoutPricing.discountMode, value: checkoutPricing.discountValue, voucher }, checkoutPricing.settings)
    }
    return computeReceiptSaleAmounts(lines, requestedDiscount ?? 0)
  } catch (error) {
    throw new CheckoutError({
      kind: 'invalid-input',
      reason: error instanceof Error ? error.message : 'Nominal transaksi tidak valid',
    })
  }
}

export function assertPayment(input: PaymentInput, total: number): void {
  if (!Number.isSafeInteger(input.paid) || input.paid < 0) {
    throw new CheckoutError({ kind: 'invalid-input', reason: 'Nominal pembayaran tidak valid' })
  }
  if (input.paymentMethod.trim().length === 0) {
    throw new CheckoutError({ kind: 'invalid-input', reason: 'Metode pembayaran wajib diisi' })
  }
  const enabled = input.checkoutPricing?.settings.payment_methods
  const allowed = (method: string) => ['cash', 'qris', 'transfer', 'edc'].includes(method) && (!enabled || enabled[method as keyof typeof enabled])
  if (!Number.isSafeInteger(total) || total < 0 || input.paid < total) {
    throw new CheckoutError({ kind: 'invalid-input', reason: 'Pembayaran belum mencukupi total tagihan.' })
  }
  const allocations = input.paymentAllocations
  if (allocations === undefined) {
    if (!allowed(input.paymentMethod)
      || (input.paymentMethod !== 'cash' && input.paid !== total)
      || (input.evidence && (input.paymentMethod === 'cash'
        || input.evidence.photo.size === 0
        || input.evidence.paymentMethod && input.evidence.paymentMethod !== input.paymentMethod
        || input.evidence.amount !== undefined && input.evidence.amount !== total))) {
      throw new CheckoutError({ kind: 'invalid-input', reason: 'Metode atau nominal pembayaran tunggal tidak valid.' })
    }
    return
  }
  if (!Array.isArray(allocations) || allocations.length < 2 || allocations.length > 4 || input.paymentMethod !== 'mixed'
    || allocations.some((item) => !allowed(item.method)
      || !Number.isSafeInteger(item.amount) || item.amount <= 0)
    || new Set(allocations.map((item) => item.method)).size !== allocations.length
    || allocations.reduce((sum, item) => sum + item.amount, 0) !== input.paid
    || input.paid - total > (allocations.find((item) => item.method === 'cash')?.amount ?? 0)
    || (input.evidence && (!input.evidence.paymentMethod
      || input.evidence.amount !== allocations.find((item) => item.method === input.evidence!.paymentMethod)?.amount))) {
    throw new CheckoutError({ kind: 'invalid-input', reason: 'Alokasi pembayaran campuran tidak valid. Jumlah seluruh metode harus sesuai uang diterima; kembalian hanya dari tunai. Foto bukti harus terkait satu tender non-tunai yang sama nominalnya.' })
  }
}

export function assertCashierSession(input: PaymentInput): void {
  if (!hasCashierSession(input.sessionId)) {
    throw new CheckoutError({ kind: 'session-required' })
  }
}

export function assertDeviceId(deviceId: string): void {
  if (deviceId.trim().length === 0) {
    throw new CheckoutError({ kind: 'invalid-input', reason: 'ID perangkat wajib diisi' })
  }
}
