import type { PaymentAllocation, Sale } from '@/db/types'

export const PAYMENT_METHODS = ['cash', 'qris', 'transfer', 'edc'] as const

function isMethod(value: unknown): value is PaymentAllocation['method'] {
  return PAYMENT_METHODS.some((method) => method === value)
}

/** Stored as JSON text in SQLite, sent as an array to the API. Never infer an unknown split. */
export function parsePaymentAllocations(value: unknown): PaymentAllocation[] | null {
  if (value == null) return null
  let parsed: unknown = value
  if (typeof value === 'string') {
    try { parsed = JSON.parse(value) } catch { return null }
  }
  if (!Array.isArray(parsed) || parsed.length === 0 || parsed.length > PAYMENT_METHODS.length) return null
  const seen = new Set<string>()
  const allocations: PaymentAllocation[] = []
  for (const item of parsed) {
    if (typeof item !== 'object' || !item || Array.isArray(item)) return null
    const { method, amount } = item as Record<string, unknown>
    if (!isMethod(method) || !Number.isSafeInteger(amount) || (amount as number) < 1 || seen.has(method)) return null
    seen.add(method)
    allocations.push({ method, amount: amount as number })
  }
  return allocations
}

export function settledTenderAmounts(sale: Pick<Sale, 'payment_method' | 'payment_allocations' | 'paid' | 'total' | 'change_due'>): PaymentAllocation[] | null {
  if (![sale.paid, sale.total, sale.change_due].every((value) => Number.isSafeInteger(value) && value >= 0)
    || sale.paid - sale.total !== sale.change_due) return null
  const allocations = parsePaymentAllocations(sale.payment_allocations)
  if (allocations) {
    const gross = allocations.reduce((sum, item) => sum + item.amount, 0)
    const change = sale.paid - sale.total
    const cash = allocations.find((item) => item.method === 'cash')?.amount ?? 0
    if (!Number.isSafeInteger(gross) || gross !== sale.paid || change !== sale.change_due || change < 0 || change > cash
      || (allocations.length > 1 ? sale.payment_method !== 'mixed' : sale.payment_method !== allocations[0].method)) return null
    return allocations.map((item) => ({ ...item, amount: item.method === 'cash' ? item.amount - change : item.amount }))
  }
  if (sale.payment_allocations != null || !isMethod(sale.payment_method)
    || (sale.payment_method !== 'cash' && (sale.paid !== sale.total || sale.change_due !== 0))) return null
  return [{ method: sale.payment_method, amount: sale.total }]
}

export function netCashForSale(sale: Pick<Sale, 'payment_method' | 'payment_allocations' | 'paid' | 'total' | 'change_due'>): number | null {
  const tenders = settledTenderAmounts(sale)
  return tenders ? tenders.find((item) => item.method === 'cash')?.amount ?? 0 : null
}

export interface TenderSaleSummary {
  method: string
  orders: number
  total: number
}

export function summarizeSessionTenders(
  completed: readonly Pick<Sale, 'payment_method' | 'payment_allocations' | 'paid' | 'total' | 'change_due'>[],
  voided: readonly Pick<Sale, 'payment_method' | 'payment_allocations' | 'paid' | 'total' | 'change_due'>[],
): { cashSales: number; allocationUnknown: boolean; paymentBreakdown: TenderSaleSummary[] } {
  const byMethod = new Map<string, TenderSaleSummary>()
  let cashSales = 0
  let allocationUnknown = false
  let unknownOrders = 0
  let unknownTotal = 0
  const add = (method: string, amount: number) => {
    const existing = byMethod.get(method) ?? { method, orders: 0, total: 0 }
    existing.orders++
    existing.total += amount
    byMethod.set(method, existing)
  }
  for (const sale of completed) {
    const tenders = settledTenderAmounts(sale)
    if (!tenders) {
      allocationUnknown = true
      unknownOrders++
      unknownTotal += sale.total
      continue
    }
    cashSales += tenders.find((tender) => tender.method === 'cash')?.amount ?? 0
    for (const tender of tenders) add(tender.method, tender.amount)
  }
  for (const sale of voided) {
    const tenders = settledTenderAmounts(sale)
    if (!tenders) { allocationUnknown = true; continue }
    cashSales += tenders.find((tender) => tender.method === 'cash')?.amount ?? 0
  }
  if (unknownOrders) byMethod.set('Alokasi tidak tersedia', { method: 'Alokasi tidak tersedia', orders: unknownOrders, total: unknownTotal })
  return { cashSales, allocationUnknown, paymentBreakdown: [...byMethod.values()].sort((a, b) => a.method.localeCompare(b.method)) }
}

/** The server contract accepts an array; local SQLite/outbox stores JSON text. */
export function salesPayloadForApi(payload: unknown): unknown {
  if (!payload || typeof payload !== 'object' || Array.isArray(payload)) return payload
  const row = payload as Record<string, unknown>
  if (!Object.hasOwn(row, 'payment_allocations')) return payload
  if (row.payment_allocations === null) return payload
  const parsed = parsePaymentAllocations(row.payment_allocations)
  if (!parsed) throw new Error('Alokasi pembayaran lokal tidak valid. Sinkronisasi dihentikan untuk menjaga data transaksi.')
  if (typeof row.payment_method !== 'string') throw new Error('Metode pembayaran lokal tidak valid; sinkronisasi dihentikan.')
  const validated = settledTenderAmounts({
    payment_method: row.payment_method,
    payment_allocations: JSON.stringify(parsed),
    paid: Number(row.paid), total: Number(row.total), change_due: Number(row.change_due),
  } as Sale)
  if (!validated) throw new Error('Nominal alokasi pembayaran tidak sesuai transaksi; sinkronisasi dihentikan untuk menjaga data.')
  return { ...row, payment_allocations: parsed }
}
