export interface SaleItemSnapshotNameInput {
  readonly name: string
  readonly description?: string
  readonly isManual?: boolean
  readonly origin?: 'catalog' | 'manual'
}

export function saleItemNameSnapshot(snapshot: SaleItemSnapshotNameInput): string {
  return snapshot.isManual || snapshot.origin === 'manual'
    ? snapshot.name
    : snapshot.description?.trim() ? `${snapshot.name} — ${snapshot.description.trim()}` : snapshot.name
}
