import type { ModifierSnapshotItem } from '@/db/types'

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

/**
 * Local SQLite stores this snapshot as JSON text; the sync API contract uses
 * an array. Validate both representations before crossing either boundary.
 * Never include snapshot contents in errors because they are transaction data.
 */
export function parseModifierSnapshot(value: unknown): ModifierSnapshotItem[] {
  let parsed = value
  if (typeof parsed === 'string') {
    try {
      parsed = JSON.parse(parsed) as unknown
    } catch {
      throw new Error('Snapshot variasi item tidak valid; sinkronisasi dihentikan untuk menjaga data.')
    }
  }
  if (parsed == null) return []
  if (!Array.isArray(parsed)) {
    throw new Error('Snapshot variasi item tidak valid; sinkronisasi dihentikan untuk menjaga data.')
  }

  const result: ModifierSnapshotItem[] = []
  for (const item of parsed) {
    if (!isRecord(item)
      || typeof item.group_id !== 'string'
      || typeof item.group_name !== 'string'
      || typeof item.option_id !== 'string'
      || typeof item.option_name !== 'string'
      || !Number.isSafeInteger(item.price_delta)) {
      throw new Error('Snapshot variasi item tidak valid; sinkronisasi dihentikan untuk menjaga data.')
    }
    result.push({
      group_id: item.group_id,
      group_name: item.group_name,
      option_id: item.option_id,
      option_name: item.option_name,
      price_delta: item.price_delta as number,
    })
  }
  return result
}

/** Convert SQLite JSON-text field to the canonical API array representation. */
export function saleItemPayloadForApi(payload: unknown): unknown {
  if (!isRecord(payload) || !Object.hasOwn(payload, 'modifiers_snapshot')) return payload
  return { ...payload, modifiers_snapshot: parseModifierSnapshot(payload.modifiers_snapshot) }
}
