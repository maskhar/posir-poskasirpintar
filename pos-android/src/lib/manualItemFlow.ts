/** Require a safe price before asking for the cashier's description. */
export function validManualItemPrice(price: number): boolean {
  return Number.isSafeInteger(price) && price > 0
}

export function manualItemDraft(price: number, description: string): { price: number; name: string } | null {
  const name = description.trim()
  return validManualItemPrice(price) && name.length > 0 && name.length <= 120 ? { price, name } : null
}
