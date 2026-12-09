import type { Db, Product, Sale } from '@/db/types'
import { CashflowCategoryRepository } from '@/repositories/cashflowCategory.repo'
import { CashflowEntryRepository } from '@/repositories/cashflowEntry.repo'
import { ProductRepository } from '@/repositories/product.repo'
import { CheckoutError, type CheckoutLine } from '@/services/checkout.contract'
import { OFFLINE_STOCK_BLOCK_MESSAGE, shouldBlockOfflineStock } from '@/services/checkoutRules'

export interface StockAdjustment {
  readonly product: Product
  readonly qty: number
}

export async function validateSaleStock(
  db: Db,
  lines: readonly CheckoutLine[],
  offlineProtected = false,
): Promise<readonly StockAdjustment[]> {
  const quantities = new Map<string, number>()
  for (const line of lines) {
    if (!line.productId || line.isManual) continue
    quantities.set(line.productId, (quantities.get(line.productId) ?? 0) + line.qty)
  }
  const productIds = Array.from(quantities.keys())
  if (!productIds.length) return []
  const products = await db.query<Product>(
    `SELECT * FROM products WHERE id IN (${productIds.map(() => '?').join(', ')})`,
    productIds,
  )
  const byId = new Map(products.map((product) => [product.id, product]))
  const adjustments: StockAdjustment[] = []
  for (const [productId, qty] of quantities) {
    const product = byId.get(productId)
    if (product === undefined) throw new CheckoutError({ kind: 'product-missing', productId })
    if (product.deleted_at !== null) throw new CheckoutError({ kind: 'product-deleted', productId })
    if (product.active === 0) throw new CheckoutError({ kind: 'product-inactive', productId })
    if (product.track_stock !== 0) {
      if (offlineProtected && shouldBlockOfflineStock(true, product.stock)) {
        throw new CheckoutError({ kind: 'invalid-input', reason: OFFLINE_STOCK_BLOCK_MESSAGE })
      }
      if (product.stock < qty) {
        throw new CheckoutError({
          kind: 'insufficient-stock',
          productId,
          requested: qty,
          available: product.stock,
        })
      }
      adjustments.push({ product, qty })
    }
  }
  return adjustments
}

export async function applySaleStock(
  db: Db,
  adjustments: readonly StockAdjustment[],
  syncProductStock = true,
): Promise<void> {
  const repository = new ProductRepository(db)
  for (const adjustment of adjustments) {
    const stock = adjustment.product.stock - adjustment.qty
    const applied = syncProductStock
      ? (await repository.update(adjustment.product.id, { stock })) !== null
      : await repository.setLocalSaleStock(adjustment.product.id, stock)
    if (!applied) {
      throw new CheckoutError({ kind: 'product-missing', productId: adjustment.product.id })
    }
  }
}

export async function createSaleCashflow(
  db: Db,
  sale: Sale,
  occurredAt: number,
): Promise<void> {
  const category = await new CashflowCategoryRepository(db).systemSales()
  await new CashflowEntryRepository(db).create({
    category_id: category?.id ?? null,
    session_id: sale.session_id,
    direction: 'debit',
    amount: sale.total,
    source: 'sale',
    source_ref: sale.id,
    note: `Penjualan ${sale.number}`,
    occurred_at: occurredAt,
  })
}
