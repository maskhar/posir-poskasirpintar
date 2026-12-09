import type { Db } from '@/db/types'
import type { CheckoutLine } from '@/services/checkout.contract'
import { uuid } from '@/lib/uuid'
import { nowMs } from '@/lib/datetime'

/**
 * Promote temporary cashier-entered lines to catalog products inside the same
 * local transaction as paid sale creation. A rollback leaves no catalog row.
 */
export async function materializeManualLines(db: Db, lines: readonly CheckoutLine[]): Promise<CheckoutLine[]> {
  const created = new Map<string, string>()
  const result: CheckoutLine[] = []

  for (const line of lines) {
    if (!line.isManual) {
      if (!line.productId) throw new Error('Produk transaksi tidak ditemukan.')
      result.push(line)
      continue
    }

    const name = line.name.trim()
    if (!name || !Number.isSafeInteger(line.price) || line.price < 0) {
      throw new Error('Nama dan harga item manual tidak valid.')
    }
    // Keep exact normalized casing: backend promotion validation compares the
    // paid line snapshot with its catalog row name.
    const key = `${name}\u0000${line.price}`
    let productId = created.get(key)
    if (!productId) {
      const matches = await db.query<{ id: string }>(
        'SELECT id FROM products WHERE name = ? AND price = ? AND active = 1 AND deleted_at IS NULL ORDER BY created_at LIMIT 1',
        [name, line.price],
      )
      productId = matches[0]?.id
      if (!productId) {
        productId = uuid()
        const now = nowMs()
        // Local catalog visibility only. No `products` outbox insert is sent:
        // the backend derives this catalog row from the paid manual sale item,
        // so cashier does not gain general catalog.manage permissions.
        await db.run(`INSERT INTO products (
          id, category_id, name, sku, barcode, barcode_type, price, cost,
          track_stock, stock, image_path, active, created_at, updated_at,
          deleted_at, dirty, sync_version, remote_id
        ) VALUES (?, NULL, ?, NULL, NULL, 'EAN13', ?, 0, 0, 0, NULL, 1, ?, 0, NULL, 0, 0, NULL)`,
        [productId, name, line.price, now])
      }
      created.set(key, productId)
    }
    result.push({ ...line, productId, name, isManual: true })
  }

  return result
}
