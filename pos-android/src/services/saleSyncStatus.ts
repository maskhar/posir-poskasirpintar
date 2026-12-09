export interface SaleSyncStatusInput {
  saleDirty: number | null | undefined
  saleOutboxCount: number
  relatedPendingCount: number
  checkError: string
}

/** Only recorded, unacknowledged changes make Void wait for synchronization. */
export function isSaleSyncVerified(input: SaleSyncStatusInput): boolean {
  return input.saleDirty === 0
    && input.saleOutboxCount === 0
    && input.relatedPendingCount === 0
    && input.checkError.length === 0
}

export function saleNeedsSync(input: SaleSyncStatusInput): boolean {
  return input.saleDirty === 1
    || input.saleOutboxCount > 0
    || input.relatedPendingCount > 0
    || input.checkError.length > 0
}
