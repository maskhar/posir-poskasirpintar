import assert from 'node:assert/strict'
import test from 'node:test'
import { currentSyncOriginStoreId } from '../src/db/syncOrigin.ts'
import type { Db } from '../src/db/types.ts'

function fakeDb(values: Record<string, string | null>): Db {
  return {
    get inTransaction() { return false },
    async query<T>(sql: string): Promise<T[]> {
      if (!sql.includes('FROM settings')) return []
      return Object.entries(values).map(([key, value]) => ({ key, value })) as T[]
    },
    async run() { return { changes: 0 } },
    async execute() {},
    async transaction<T>(fn: (tx: Db) => Promise<T>) { return fn(this) },
  }
}

test('new local outbox row binds to selected outlet', async () => {
  assert.equal(await currentSyncOriginStoreId(fakeDb({ account_store_id: '14' })), '14')
})

test('offline work after logout keeps the previous outlet origin', async () => {
  assert.equal(await currentSyncOriginStoreId(fakeDb({ account_store_id: '', account_previous_store_id: '14' })), '14')
})

test('conflicting current and previous outlet metadata remains unbound', async () => {
  assert.equal(await currentSyncOriginStoreId(fakeDb({ account_store_id: '15', account_previous_store_id: '14' })), null)
})

test('missing outlet metadata remains unknown rather than guessed', async () => {
  assert.equal(await currentSyncOriginStoreId(fakeDb({})), null)
})
