import { BaseRepository } from '@/db/BaseRepository'
import type { SaleItem } from '@/db/types'
import type { ModifierSnapshotItem } from '@/db/types'
import { saleItemNameSnapshot } from '@/services/saleItemSnapshot'

export interface SaleItemSnapshot {
  readonly productId: string | null
  readonly isManual?: boolean
  readonly origin?: 'catalog' | 'manual'
  readonly name: string
  readonly price: number
  readonly qty: number
  readonly discount?: number
  readonly description?: string
  readonly modifiers?: readonly ModifierSnapshotItem[]
  readonly modifierTotal?: number
}

export class SaleItemRepository extends BaseRepository<SaleItem> {
  protected readonly table = 'sale_items'

  bySale(saleId: string): Promise<SaleItem[]> {
    return this.list({
      where: 'sale_id = ?',
      params: [saleId],
      orderBy: 'created_at ASC',
    })
  }

  listForSession(sessionId: string): Promise<SaleItem[]> {
    return this.db.query<SaleItem>(
      `SELECT sale_items.* FROM sale_items
       INNER JOIN sales ON sales.id = sale_items.sale_id
       WHERE sales.session_id = ? AND sales.deleted_at IS NULL AND sales.status <> 'open'
         AND sale_items.deleted_at IS NULL
       ORDER BY sales.sold_at ASC, sale_items.created_at ASC`,
      [sessionId],
    )
  }

  async createSnapshots(
    saleId: string,
    snapshots: readonly SaleItemSnapshot[],
  ): Promise<SaleItem[]> {
    const items: SaleItem[] = []
    for (const snapshot of snapshots) {
      const item = await this.create({
        sale_id: saleId,
        product_id: snapshot.productId,
        origin: snapshot.isManual || snapshot.origin === 'manual' ? 'manual' : 'catalog',
        // Manual line name is the server-promoted catalog identity. Keep it
        // exact; a presentation-only note must not rename the promoted item.
        name_snapshot: saleItemNameSnapshot(snapshot),
        price_snapshot: snapshot.price,
        qty: snapshot.qty,
        discount: snapshot.discount ?? 0,
        line_total: (snapshot.price + (snapshot.modifierTotal ?? 0)) * snapshot.qty - (snapshot.discount ?? 0),
        modifiers_snapshot: JSON.stringify(snapshot.modifiers ?? []),
        modifier_total_snapshot: snapshot.modifierTotal ?? 0,
      })
      items.push(item)
    }
    return items
  }

  async tombstoneActiveBySale(saleId: string): Promise<void> {
    const activeItems = await this.bySale(saleId)
    for (const item of activeItems) {
      await this.softDelete(item.id)
    }
  }

  async replaceActiveSnapshots(
    saleId: string,
    snapshots: readonly SaleItemSnapshot[],
  ): Promise<SaleItem[]> {
    await this.tombstoneActiveBySale(saleId)
    return this.createSnapshots(saleId, snapshots)
  }

  /** Item + info struk (nomor & waktu) untuk rentang tanggal — dipakai export. */
  listBetween(
    from: number,
    to: number,
    limit = 100000,
  ): Promise<(SaleItem & { number: string; sold_at: number })[]> {
    return this.db.query<SaleItem & { number: string; sold_at: number }>(
      `SELECT si.*, s.number AS number, s.sold_at AS sold_at
       FROM sale_items si JOIN sales s ON s.id = si.sale_id
       WHERE si.deleted_at IS NULL AND s.deleted_at IS NULL AND s.sold_at BETWEEN ? AND ?
       ORDER BY s.sold_at DESC, si.created_at ASC LIMIT ?`,
      [from, to, limit],
    )
  }
}
