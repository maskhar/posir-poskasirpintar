import type { Db, ModifierGroup, ModifierOption, ModifierSnapshotItem, Product, ProductModifierGroup } from '@/db/types'

/** Keep the stepper bounded, and reserve two units when protected offline sales require it. */
export function availableModifierQuantity(
  product: Pick<Product, 'id' | 'track_stock' | 'stock'>,
  cartLines: readonly { productId: string; qty: number }[],
  offlineReserve = 0,
): number {
  const maxQuantity = 999
  if (!product.track_stock) return maxQuantity
  const inCart = cartLines.reduce((sum, line) => line.productId === product.id ? sum + line.qty : sum, 0)
  return Math.max(0, Math.min(maxQuantity, product.stock - inCart - offlineReserve))
}

export interface ModifierChoice {
  assignment: ProductModifierGroup
  group: ModifierGroup
  options: ModifierOption[]
}

export async function productModifierChoices(db: Db, productId: string): Promise<ModifierChoice[]> {
  const assignments = await db.query<ProductModifierGroup>(
    'SELECT * FROM product_modifier_groups WHERE product_id = ? AND deleted_at IS NULL ORDER BY sort_order ASC', [productId],
  )
  const choices: ModifierChoice[] = []
  for (const assignment of assignments) {
    const [group] = await db.query<ModifierGroup>('SELECT * FROM modifier_groups WHERE id = ? AND deleted_at IS NULL AND active = 1', [assignment.modifier_group_id])
    if (!group) {
      throw new Error('Variasi produk belum lengkap pada perangkat ini. Sinkronkan katalog sebelum menjual.')
    }
    const options = await db.query<ModifierOption>(
      'SELECT * FROM modifier_options WHERE group_id = ? AND deleted_at IS NULL AND active = 1 ORDER BY sort_order ASC', [group.id],
    )
    choices.push({ assignment, group, options })
  }
  return choices
}

export function selectedModifierSnapshots(choices: readonly ModifierChoice[], ids: readonly string[]): ModifierSnapshotItem[] {
  const selected = new Set(ids)
  if (selected.size !== ids.length) throw new Error('Pilihan variasi ganda tidak valid.')
  const snapshots: ModifierSnapshotItem[] = []
  for (const { group, options, assignment } of choices) {
    const groupOptions = options.filter((option) => selected.has(option.id))
    const min = assignment.required ? Math.max(1, assignment.min_select) : assignment.min_select
    if (groupOptions.length < min || groupOptions.length > assignment.max_select) {
      throw new Error(`Pilih ${min}-${assignment.max_select} variasi ${group.name}.`)
    }
    for (const option of groupOptions) {
      snapshots.push({ group_id: group.id, group_name: group.name, option_id: option.id, option_name: option.name, price_delta: option.price_delta })
    }
  }
  if (snapshots.length !== ids.length) throw new Error('Pilihan variasi tidak terdaftar pada produk ini.')
  return snapshots
}

export async function assertValidModifiersForSale(db: Db, lines: readonly {
  productId: string | null; isManual?: boolean; modifiers?: readonly ModifierSnapshotItem[]; modifierTotal?: number
}[]): Promise<void> {
  for (const line of lines) {
    // Manual cart items have no catalog assignment until successful payment.
    if (line.isManual) continue
    if (!line.productId) throw new Error('Produk transaksi tidak ditemukan.')
    const choices = await productModifierChoices(db, line.productId)
    const resolved = selectedModifierSnapshots(choices, (line.modifiers ?? []).map((item) => item.option_id))
    if (JSON.stringify(resolved) !== JSON.stringify(line.modifiers ?? [])
      || resolved.reduce((sum, item) => sum + item.price_delta, 0) !== (line.modifierTotal ?? 0)) {
      throw new Error('Variasi produk berubah. Pilih kembali variasi sebelum transaksi.')
    }
  }
}
