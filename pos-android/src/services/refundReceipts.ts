import type { SaleRefundRecord } from '@/services/api/client'

type VerifiedRefund = Pick<SaleRefundRecord, 'id' | 'sale_id' | 'amount' | 'method' | 'refunded_at'>
export interface PendingRefundDraft {
  key: string
  amount: number
  method: SaleRefundRecord['method']
  reason: string
  /** Exact cash drawer shift used on first attempt; replay unchanged after timeout. */
  session_id: string | null
}
const KEY_PREFIX = 'carubra_verified_refunds_v1:'
const PENDING_PREFIX = 'carubra_pending_refund_v1:'

function storage(): Storage | null {
  try { return typeof localStorage === 'undefined' ? null : localStorage } catch { return null }
}

/** Store only refund rows returned by the backend; never local/offline requests. */
export function recordVerifiedRefund(storeId: string | number, refund: SaleRefundRecord): void {
  const target = storage()
  if (!target || !String(storeId)) return
  const key = KEY_PREFIX + String(storeId)
  let rows = readVerifiedRefunds(storeId)
  rows = rows.filter((row) => row.id !== refund.id)
  rows.push({ id: refund.id, sale_id: refund.sale_id, amount: refund.amount, method: refund.method, refunded_at: refund.refunded_at })
  try { target.setItem(key, JSON.stringify(rows.slice(-1000))) } catch { /* Reporting can continue without a local history cache. */ }
}

/** Session cache is tenant-keyed; server remains source of truth for refund history. */
export function readVerifiedRefunds(storeId: string | number | null | undefined): VerifiedRefund[] {
  const target = storage()
  if (!target || storeId == null) return []
  try {
    const raw = target.getItem(KEY_PREFIX + String(storeId))
    if (!raw) return []
    const value: unknown = JSON.parse(raw)
    if (!Array.isArray(value)) return []
    return value.filter((row): row is VerifiedRefund => !!row
      && typeof row === 'object'
      && typeof row.id === 'string'
      && typeof row.sale_id === 'string'
      && Number.isSafeInteger(row.amount)
      && ['cash', 'qris', 'transfer', 'edc'].includes(row.method)
      && typeof row.refunded_at === 'string')
  } catch { return [] }
}

export function savePendingRefund(storeId: string | number, saleId: string, draft: PendingRefundDraft): void {
  const target = storage()
  if (!target || !String(storeId) || !saleId) return
  try { target.setItem(`${PENDING_PREFIX}${storeId}:${saleId}`, JSON.stringify(draft)) } catch { /* In-memory retry remains available this session. */ }
}

export function readPendingRefund(storeId: string | number | null | undefined, saleId: string): PendingRefundDraft | null {
  const target = storage()
  if (!target || storeId == null || !saleId) return null
  try {
    const value: unknown = JSON.parse(target.getItem(`${PENDING_PREFIX}${storeId}:${saleId}`) ?? 'null')
    if (!value || typeof value !== 'object') return null
    const row = value as Partial<PendingRefundDraft>
    if (typeof row.key !== 'string' || !Number.isSafeInteger(row.amount)
      || !['cash', 'qris', 'transfer', 'edc'].includes(row.method ?? '')
      || typeof row.reason !== 'string'
      || !(row.session_id === null || typeof row.session_id === 'string')) return null
    return row as PendingRefundDraft
  } catch { return null }
}

export function clearPendingRefund(storeId: string | number | null | undefined, saleId: string): void {
  const target = storage()
  if (!target || storeId == null || !saleId) return
  try { target.removeItem(`${PENDING_PREFIX}${storeId}:${saleId}`) } catch { /* Keep page functional if storage is unavailable. */ }
}
