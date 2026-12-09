import { BaseRepository } from '@/db/BaseRepository'
import type { CashierSession } from '@/db/types'
import { summarizeSessionTenders } from '@/services/paymentAllocations'

export interface SessionRefundSummary {
  amount: number
  method: string
}

export interface SessionPaymentMethodSummary {
  method: string
  orders: number
  total: number
}

export interface SessionProductSummary {
  name: string
  origin: 'catalog' | 'manual'
  modifiersSnapshot: string
  quantity: number
  total: number
}

/** Ringkasan uang sesi buat hitung expected cash saat tutup kasir. */
export interface SessionCashSummary {
  openingCash: number
  cashSales: number // penjualan TUNAI dalam sesi (yang nambah laci)
  salesCount: number // jumlah transaksi selesai dalam sesi (semua metode)
  salesTotal: number // omzet semua metode dalam sesi
  refundTotal: number // total refund yang berhasil dikonfirmasi untuk sesi
  cashRefunds: number // refund tunai yang mengurangi isi laci
  legacyRefundCount: number
  voidCount: number
  voidTotal: number // nilai transaksi Void, terpisah dari omzet
  cashReturnedTotal: number // seluruh pengembalian tunai terkait Void
  cashVoidReturns: number // hanya mengurangi laci jika Void terjadi sebelum sesi tutup
  netSales: number // completed salesTotal - legacy refunds; Void sales excluded
  manualIn: number // cashflow manual debit (uang masuk laci)
  manualOut: number // cashflow manual credit (uang keluar laci)
  expectedCash: number // opening + gross cash received - all cash outflows
  /** Existing unknown splits keep the cash estimate explicitly provisional. */
  allocationUnknown?: boolean
  paymentBreakdown: SessionPaymentMethodSummary[]
  productBreakdown: SessionProductSummary[]
}

export class CashierSessionRepository extends BaseRepository<CashierSession> {
  protected readonly table = 'cashier_sessions'

  /** Sesi yang masih terbuka (harusnya paling banyak satu). */
  async current(): Promise<CashierSession | null> {
    const rows = await this.db.query<CashierSession>(
      `SELECT * FROM cashier_sessions
       WHERE status = 'open' AND deleted_at IS NULL
       ORDER BY opened_at DESC LIMIT 1`,
    )
    return rows[0] ?? null
  }

  /** Riwayat sesi terbaru (default 30). */
  listRecent(limit = 30): Promise<CashierSession[]> {
    return this.db.query<CashierSession>(
      `SELECT * FROM cashier_sessions WHERE deleted_at IS NULL
       ORDER BY opened_at DESC LIMIT ?`,
      [limit],
    )
  }

  /**
   * Hitung ringkasan uang sesi. Kas dihitung dari alokasi tunai bersih
   * setelah kembalian, bukan dari seluruh nilai pesanan campuran. Cashflow
   * 'sale' otomatis di-skip (source='manual') agar tidak dobel-hitung.
   * Refund hanya masuk jika request berhasil dipastikan oleh caller. Ketika
   * endpoint refund tidak dapat diakses, kirim array kosong dan tandai laporan
   * belum lengkap di UI/struk—jangan anggap ketiadaan data sebagai nol final.
   */
  async summary(session: CashierSession, refunds: SessionRefundSummary[] = []): Promise<SessionCashSummary> {
    const paymentBreakdown = await this.db.query<SessionPaymentMethodSummary>(
      `SELECT payment_method AS method, COUNT(*) AS orders,
         COALESCE(SUM(total), 0) AS total
       FROM sales
       WHERE session_id = ? AND status = 'completed' AND deleted_at IS NULL
       GROUP BY payment_method
       ORDER BY payment_method`,
      [session.id],
    )

    const productBreakdown = await this.db.query<SessionProductSummary>(
      `SELECT sale_items.name_snapshot AS name,
         COALESCE(sale_items.origin, 'catalog') AS origin,
         COALESCE(sale_items.modifiers_snapshot, '[]') AS modifiersSnapshot,
         SUM(sale_items.qty) AS quantity,
         COALESCE(SUM(sale_items.line_total), 0) AS total
       FROM sale_items
       INNER JOIN sales ON sales.id = sale_items.sale_id
       WHERE sales.session_id = ? AND sales.status = 'completed' AND sales.deleted_at IS NULL
         AND sale_items.deleted_at IS NULL
       GROUP BY sale_items.name_snapshot, COALESCE(sale_items.origin, 'catalog'), COALESCE(sale_items.modifiers_snapshot, '[]')
       ORDER BY sale_items.name_snapshot, COALESCE(sale_items.origin, 'catalog'), COALESCE(sale_items.modifiers_snapshot, '[]')`,
      [session.id],
    )

    const [manual] = await this.db.query<{ manual_in: number; manual_out: number }>(
      `SELECT
         COALESCE(SUM(CASE WHEN direction = 'debit' THEN amount END), 0) AS manual_in,
         COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount END), 0) AS manual_out
       FROM cashflow_entries
       WHERE session_id = ? AND source = 'manual' AND deleted_at IS NULL`,
      [session.id],
    )

    const voidRows = await this.db.query<{
      total: number
      payment_method: string
      payment_allocations: string | null
      paid: number
      change_due: number
      cash_returned_amount: number | null
      voided_at: string | null
    }>(
      `SELECT total, payment_method, payment_allocations, paid, change_due, cash_returned_amount, voided_at
       FROM sales WHERE session_id = ? AND status = 'void' AND deleted_at IS NULL`,
      [session.id],
    )

    const completedSales = await this.db.query<{
      total: number; payment_method: string; payment_allocations: string | null
      paid: number; change_due: number
    }>(
      `SELECT total, payment_method, payment_allocations, paid, change_due
       FROM sales WHERE session_id = ? AND status = 'completed' AND deleted_at IS NULL`,
      [session.id],
    )

    const safePayments = paymentBreakdown.map((row) => ({
      method: String(row.method ?? 'other'),
      orders: Number(row.orders) || 0,
      total: Number(row.total) || 0,
    }))
    const safeProducts = productBreakdown.map((row) => ({
      name: String(row.name ?? ''),
      origin: (row.origin === 'manual' ? 'manual' : 'catalog') as 'manual' | 'catalog',
      modifiersSnapshot: String(row.modifiersSnapshot ?? '[]'),
      quantity: Number(row.quantity) || 0,
      total: Number(row.total) || 0,
    }))
    // Legacy unknown splits must never silently become valid cash reconciliation.
    const tenders = summarizeSessionTenders(completedSales, voidRows)
    const { cashSales, allocationUnknown } = tenders
    const salesCount = safePayments.reduce((sum, row) => sum + row.orders, 0)
    const salesTotal = safePayments.reduce((sum, row) => sum + row.total, 0)
    const refundTotal = refunds.reduce((sum, row) => sum + Math.max(0, Number(row.amount) || 0), 0)
    const cashRefunds = refunds.reduce((sum, row) => sum + (row.method === 'cash' ? Math.max(0, Number(row.amount) || 0) : 0), 0)
    const legacyRefundCount = refunds.length
    const voidCount = voidRows.length
    const voidTotal = voidRows.reduce((sum, row) => sum + Math.max(0, Number(row.total) || 0), 0)
    const cashReturnedTotal = voidRows.reduce((sum, row) => sum + Math.max(0, Number(row.cash_returned_amount) || 0), 0)
    const cashVoidReturns = voidRows.reduce((sum, row) => {
      const amount = Math.max(0, Number(row.cash_returned_amount) || 0)
      if (session.closed_at == null) return sum + amount
      const voidedAt = row.voided_at ? Date.parse(row.voided_at) : Number.POSITIVE_INFINITY
      return voidedAt <= session.closed_at ? sum + amount : sum
    }, 0)
    const manualIn = manual?.manual_in ?? 0
    const manualOut = manual?.manual_out ?? 0

    return {
      openingCash: session.opening_cash,
      cashSales,
      salesCount,
      salesTotal,
      refundTotal,
      cashRefunds,
      legacyRefundCount,
      voidCount,
      voidTotal,
      cashReturnedTotal,
      cashVoidReturns,
      netSales: salesTotal - refundTotal,
      manualIn,
      manualOut,
      expectedCash: session.opening_cash + cashSales + manualIn - manualOut - cashRefunds - cashVoidReturns,
      allocationUnknown,
      paymentBreakdown: tenders.paymentBreakdown,
      productBreakdown: safeProducts,
    }
  }
}
