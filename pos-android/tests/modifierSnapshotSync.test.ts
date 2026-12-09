import assert from 'node:assert/strict'
import test from 'node:test'
import type { Db, RunResult } from '@/db/types'
import { parseModifierSnapshot, saleItemPayloadForApi } from '@/services/modifierSnapshot'
import { applyPulledRows } from '@/services/sync/applyPull'

const snapshot = [{
  group_id: 'group-level',
  group_name: 'Level',
  option_id: 'option-pedas',
  option_name: 'Pedas',
  price_delta: 1000,
}]

function fakeDb() {
  const writes: { sql: string; params: unknown[] }[] = []
  const db: Db = {
    query: async <T>(sql: string) => {
      if (sql.startsWith('PRAGMA table_info(sale_items)')) {
        return ['id', 'sale_id', 'modifiers_snapshot', 'updated_at', 'dirty'].map((name) => ({ name })) as T[]
      }
      if (sql.startsWith('SELECT updated_at, dirty FROM sale_items')) return []
      throw new Error(`Unexpected query: ${sql}`)
    },
    run: async (sql: string, params: unknown[] = []) => {
      writes.push({ sql, params })
      return { changes: 1 } satisfies RunResult
    },
    execute: async () => {},
    transaction: async <T>(fn: (tx: Db) => Promise<T>) => fn(db),
    inTransaction: false,
  }
  return { db, writes }
}

test('converts pulled modifier array into JSON text for SQLite storage', async () => {
  const { db, writes } = fakeDb()
  await applyPulledRows(db, 'sale_items', [{
    id: 'item-1', sale_id: 'sale-1', modifiers_snapshot: snapshot, updated_at: 10,
  }])

  assert.ok(writes[0]?.params.includes(JSON.stringify(snapshot)))
})

test('preserves valid JSON text from API as normalized SQLite JSON text', async () => {
  const { db, writes } = fakeDb()
  await applyPulledRows(db, 'sale_items', [{
    id: 'item-2', sale_id: 'sale-1', modifiers_snapshot: JSON.stringify(snapshot), updated_at: 11,
  }])

  assert.ok(writes[0]?.params.includes(JSON.stringify(snapshot)))
})

test('normalizes valid local JSON text to canonical API array', () => {
  assert.deepEqual(saleItemPayloadForApi({ id: 'item-1', modifiers_snapshot: JSON.stringify(snapshot) }), {
    id: 'item-1', modifiers_snapshot: snapshot,
  })
  assert.deepEqual(saleItemPayloadForApi({ id: 'item-1', modifiers_snapshot: snapshot }), {
    id: 'item-1', modifiers_snapshot: snapshot,
  })
})

test('fails closed on malformed JSON, non-list snapshot, and invalid list entries', () => {
  for (const value of ['{bad json', '{"id":"not-a-list"}', '[{"unexpected":true}]']) {
    assert.throws(() => parseModifierSnapshot(value), /Snapshot variasi item tidak valid/)
  }
  assert.throws(() => saleItemPayloadForApi({ modifiers_snapshot: '{bad json' }), /Snapshot variasi item tidak valid/)
})
