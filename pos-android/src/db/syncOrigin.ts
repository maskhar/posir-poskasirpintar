import type { Db } from './types'

const ACCOUNT_STORE_KEY = 'account_store_id'
const PREVIOUS_STORE_KEY = 'account_previous_store_id'

/**
 * Resolve the locally selected cloud outlet for a new outbox row.
 * The previous outlet is used only while the authenticated store key is empty
 * (for example, a cashier finishing offline work after logout).
 */
export async function currentSyncOriginStoreId(db: Db): Promise<string | null> {
  const rows = await db.query<{ key: string; value: string | null }>(
    'SELECT key, value FROM settings WHERE key IN (?, ?)',
    [ACCOUNT_STORE_KEY, PREVIOUS_STORE_KEY],
  )
  const values = new Map(rows.map((row) => [row.key, row.value?.trim() ?? '']))
  const current = values.get(ACCOUNT_STORE_KEY) || ''
  const previous = values.get(PREVIOUS_STORE_KEY) || ''
  if (current && previous && current !== previous) return null
  return current || previous || null
}
