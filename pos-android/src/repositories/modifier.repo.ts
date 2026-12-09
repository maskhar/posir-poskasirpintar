import { BaseRepository } from '@/db/BaseRepository'
import type { ModifierGroup, ModifierOption, ProductModifierGroup } from '@/db/types'

export class ModifierGroupRepository extends BaseRepository<ModifierGroup> {
  protected readonly table = 'modifier_groups'
  listActive(): Promise<ModifierGroup[]> { return this.list({ where: 'active = 1', orderBy: 'sort_order, name' }) }
}

export class ModifierOptionRepository extends BaseRepository<ModifierOption> {
  protected readonly table = 'modifier_options'
  listByGroup(groupId: string): Promise<ModifierOption[]> { return this.list({ where: 'group_id = ? AND active = 1', params: [groupId], orderBy: 'sort_order, name' }) }
}

export class ProductModifierGroupRepository extends BaseRepository<ProductModifierGroup> {
  protected readonly table = 'product_modifier_groups'
  listByProduct(productId: string): Promise<ProductModifierGroup[]> { return this.list({ where: 'product_id = ?', params: [productId], orderBy: 'sort_order' }) }
}
