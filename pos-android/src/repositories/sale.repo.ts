import { BaseRepository } from '@/db/BaseRepository'
import type { Sale } from '@/db/types'
import type { SaleVoidResponse } from '@/services/api/client'
import { persist } from '@/db/sqlite'
import { dayKey } from '@/lib/datetime'
import { netCashForSale } from '@/services/paymentAllocations'

export type DatedSale = Sale & { readonly sold_at: number }

export class SaleRepository extends BaseRepository<Sale> {
  protected readonly table = 'sales'

  /** Server-authorized Void: never create a local outbox change or claim an un-ACKed sale. */
  async applyVerifiedVoid(result: SaleVoidResponse): Promise<Sale> {
    const audit = result.void
    const time = Date.parse(audit?.voided_at ?? '')
    const cashReturnedAmount = audit?.cash_returned_amount ?? 0
    if (result.status !== 'void' || !result.sale_id || !audit?.id || !audit.reason?.trim()
      || !audit.actor_name_snapshot || !audit.approver_name_snapshot
      || !['owner_confirmation', 'owner_password'].includes(audit.approval_method)
      || !Number.isFinite(time)
      || !Number.isSafeInteger(cashReturnedAmount) || cashReturnedAmount < 0) {
      throw new Error('Audit Void dari server tidak valid; perubahan lokal tidak disimpan.')
    }
    const updated = await this.db.transaction(async (tx) => {
      const local = await this.findById(result.sale_id, tx)
      if (!local || (local.status !== 'completed' && local.status !== 'void')) {
        throw new Error('Transaksi lokal tidak cocok dengan Void server.')
      }
      const unresolved = await tx.query<{ n: number }>(
        `SELECT COUNT(*) AS n FROM outbox WHERE entity = 'sales' AND entity_id = ? AND status IN ('pending', 'failed')`,
        [result.sale_id],
      )
      if (local.dirty !== 0 || Number(unresolved[0]?.n ?? 0) !== 0) {
        throw new Error('Transaksi lokal belum di-ACK; sinkronkan sebelum menyimpan Void server.')
      }
      const patch = [audit.reason, audit.voided_at, audit.approval_method,
        audit.actor_name_snapshot, audit.approver_name_snapshot, cashReturnedAmount]
      if (local.status === 'void') {
        const existing = [local.void_reason, local.voided_at, local.void_approval_method,
          local.voided_by_name_snapshot, local.void_approver_name_snapshot, local.cash_returned_amount]
        if (existing.some((value, index) => value !== patch[index])) {
          throw new Error('Audit Void lokal berbeda dengan respons server; perlu pemeriksaan manual.')
        }
        return local
      }
      const availableCash = netCashForSale(local)
      if (availableCash === null && cashReturnedAmount !== 0) {
        throw new Error('Alokasi tunai transaksi campuran tidak tersedia; pengembalian kas Void harus nol.')
      }
      if (cashReturnedAmount > (availableCash ?? 0)) {
        throw new Error('Pengembalian kas Void melebihi tunai yang diterima.')
      }
      const update = await tx.run(
        `UPDATE sales SET status = 'void', void_reason = ?, voided_at = ?, void_approval_method = ?,
           voided_by_name_snapshot = ?, void_approver_name_snapshot = ?, cash_returned_amount = ?,
           updated_at = MAX(updated_at, ?), dirty = 0
         WHERE id = ? AND status = 'completed' AND dirty = 0 AND deleted_at IS NULL
           AND NOT EXISTS (SELECT 1 FROM outbox WHERE entity = 'sales' AND entity_id = sales.id AND status IN ('pending', 'failed'))`,
        [...patch, time, result.sale_id],
      )
      if (update.changes !== 1) throw new Error('Status transaksi berubah saat menyimpan Void; muat ulang.')
      const saved = await this.findById(result.sale_id, tx)
      if (!saved) throw new Error('Transaksi Void tidak dapat dimuat ulang.')
      return saved
    })
    if (!this.db.inTransaction) await persist()
    return updated
  }

  listRecent(limit = 50): Promise<Sale[]> {
    return this.db.query<Sale>(
      `SELECT * FROM sales WHERE deleted_at IS NULL
       ORDER BY COALESCE(sold_at, opened_at, created_at) DESC LIMIT ?`,
      [limit],
    )
  }

  listBetween(from: number, to: number, limit = 1000): Promise<DatedSale[]> {
    return this.db.query<DatedSale>(
      `SELECT * FROM sales
       WHERE deleted_at IS NULL AND status <> 'open' AND sold_at BETWEEN ? AND ?
       ORDER BY sold_at DESC LIMIT ?`,
      [from, to, limit],
    )
  }

  listOpenBills(limit = 100): Promise<Sale[]> {
    return this.db.query<Sale>(
      `SELECT * FROM sales
       WHERE deleted_at IS NULL AND status = 'open'
       ORDER BY opened_at DESC, created_at DESC LIMIT ?`,
      [limit],
    )
  }

  listForSession(sessionId: string): Promise<DatedSale[]> {
    return this.db.query<DatedSale>(
      `SELECT * FROM sales
       WHERE session_id = ? AND deleted_at IS NULL AND status <> 'open' AND sold_at IS NOT NULL
       ORDER BY sold_at ASC`,
      [sessionId],
    )
  }

  /**
   * Nomor struk device-prefixed: `<PREFIX>-<YYYYMMDD>-<seq>`.
   * seq = jumlah struk device+hari ini + 1, jadi unik & urut walau offline.
   */
  async nextNumber(prefix: string, t: number): Promise<string> {
    const base = `${prefix}-${dayKey(t).replace(/-/g, '')}`
    const rows = await this.db.query<{ n: number }>(
      `SELECT COUNT(*) AS n FROM sales WHERE number LIKE ?`,
      [`${base}-%`],
    )
    const seq = (rows[0]?.n ?? 0) + 1
    return `${base}-${String(seq).padStart(3, '0')}`
  }
}
