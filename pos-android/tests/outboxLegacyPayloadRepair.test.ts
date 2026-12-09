import assert from 'node:assert/strict'
import test from 'node:test'
import type { Db, OutboxRow } from '../src/db/types.ts'
import { OutboxRepository } from '../src/repositories/outbox.repo.ts'

type CashflowRow = Record<string, unknown> & { id: string; updated_at: number }

class OutboxDb implements Db {
  outbox: OutboxRow[]
  cashflow: CashflowRow[]
  get inTransaction() { return false }

  constructor(outbox: OutboxRow[], cashflow: CashflowRow[]) {
    this.outbox = outbox
    this.cashflow = cashflow
  }

  async query<T>(sql: string, params: unknown[] = []): Promise<T[]> {
    if (sql.includes("SELECT * FROM outbox WHERE status = 'failed'")) {
      return this.outbox.filter((row) => row.status === 'failed') as T[]
    }
    if (sql.includes('SELECT * FROM cashflow_entries WHERE id = ?')) {
      return this.cashflow.filter((row) => row.id === params[0]) as T[]
    }
    if (sql.includes("SELECT COUNT(*) AS n FROM outbox")) {
      const count = this.outbox.filter((row) => row.entity === 'cashflow_entries'
        && row.entity_id === params[0]
        && ['pending', 'failed'].includes(row.status)
        && row.id !== params[1]).length
      return [{ n: count } as T]
    }
    throw new Error(`Unhandled query: ${sql}`)
  }

  async run(sql: string, params: unknown[] = []) {
    if (sql.includes("UPDATE outbox SET payload = ?, status = 'pending'")) {
      const [payload, id] = params
      const row = this.outbox.find((item) => item.id === id && item.status === 'failed')
      if (!row) return { changes: 0 }
      row.payload = String(payload)
      row.status = 'pending'
      row.last_error = null
      return { changes: 1 }
    }
    if (sql.includes("UPDATE outbox SET status = 'pending'")) {
      const row = this.outbox.find((item) => item.id === params[0] && item.status === 'failed')
      if (!row) return { changes: 0 }
      row.status = 'pending'
      row.last_error = null
      return { changes: 1 }
    }
    throw new Error(`Unhandled run: ${sql}`)
  }

  async execute() {}
  async transaction<T>(fn: (tx: Db) => Promise<T>): Promise<T> { return fn(this) }
}

function change(overrides: Partial<OutboxRow> = {}): OutboxRow {
  return {
    id: 'outbox-cashflow', entity: 'cashflow_entries', entity_id: 'cashflow-1',
    op: 'insert', payload: JSON.stringify({ id: 'cashflow-1', amount: 12500 }),
    created_at: 10, attempts: 1, last_error: 'invalid_payload', status: 'failed',
    ...overrides,
  }
}

function cashflow(): CashflowRow {
  return {
    id: 'cashflow-1', category_id: 'category-1', session_id: 'session-1',
    direction: 'debit', amount: 12500, source: 'sale', source_ref: 'sale-1',
    note: 'Penjualan POS-001', occurred_at: 1700000000000,
    created_at: 1700000000000, updated_at: 1700000000001,
    deleted_at: null, dirty: 1, sync_version: 0, remote_id: null,
  }
}

test('rebuilds rejected cashflow payload from the persisted row even when its timestamp is valid', async () => {
  const local = cashflow()
  const rejected = change({
    payload: JSON.stringify({ id: local.id, amount: 99999, updated_at: local.updated_at }),
  })
  const db = new OutboxDb([rejected], [local])

  assert.equal(await new OutboxRepository(db).retryFailed(), 1)
  assert.deepEqual(JSON.parse(db.outbox[0]!.payload), local)
  assert.equal(db.outbox[0]!.status, 'pending')
  assert.equal(db.outbox[0]!.last_error, null)
  assert.equal(local.amount, 12500)
  assert.equal(local.updated_at, 1700000000001)
})

test('keeps invalid cashflow failure unchanged when persisted row is missing or invalid', async () => {
  for (const localRows of [[], [{ ...cashflow(), updated_at: 0 }]]) {
    const failed = change()
    const db = new OutboxDb([failed], localRows)

    assert.equal(await new OutboxRepository(db).retryFailed(), 0)
    assert.deepEqual(db.outbox[0], failed)
  }
})

test('keeps invalid cashflow failure unchanged when another mutation for that row is unresolved', async () => {
  const failed = change()
  const sibling: OutboxRow = {
    ...change({ id: 'outbox-cashflow-update', op: 'update', status: 'pending', last_error: null }),
    payload: JSON.stringify({ ...cashflow(), updated_at: 1700000000002 }),
  }
  const db = new OutboxDb([failed, sibling], [cashflow()])

  assert.equal(await new OutboxRepository(db).retryFailed(), 0)
  assert.deepEqual(db.outbox[0], failed)
  assert.deepEqual(db.outbox[1], sibling)
})

test('keeps generic retry behavior for unrelated failures', async () => {
  const failed = change({ entity: 'products', entity_id: 'product-1', last_error: 'network_error' })
  const db = new OutboxDb([failed], [])

  assert.equal(await new OutboxRepository(db).retryFailed(), 1)
  assert.equal(db.outbox[0]!.status, 'pending')
  assert.equal(db.outbox[0]!.last_error, null)
})
