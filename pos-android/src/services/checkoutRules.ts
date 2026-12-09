export const OFFLINE_STOCK_BLOCK_MESSAGE = 'Stok habis untuk transaksi offline'
export const CHECKOUT_LEASE_MS = 60 * 60 * 1000
export const PAYMENT_EVIDENCE_MAX_BYTES = 4 * 1024 * 1024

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

