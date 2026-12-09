import test from 'node:test'
import assert from 'node:assert/strict'
import type { Db, RunResult } from '@/db/types'
import { materializeManualLines } from '@/services/manualCartItems'

function fakeDb(matches: { id: string }[] = []) {
  const statements: string[] = []
  const db = {
    query: async <T>(sql: string) => {
      statements.push(sql)
      return (sql.includes('SELECT id FROM products') ? matches : []) as T[]
    },
    run: async (sql: string) => {
      statements.push(sql)
      return { changes: 1 } satisfies RunResult
    },
    execute: async () => {},
    transaction: async <T>(fn: (tx: Db) => Promise<T>) => fn(db as unknown as Db),
    inTransaction: true,
  } satisfies Db
  return { db, statements }
}

test('paid manual line receives stable local catalog ID without products outbox insert', async () => {
  const { db, statements } = fakeDb()
  const [line] = await materializeManualLines(db, [{
    productId: null, isManual: true, name: '  Nasi Goreng Putih ', price: 18000,
    qty: 1, modifiers: [], modifierTotal: 0,
  }])

  assert.match(line.productId ?? '', /^[0-9a-f-]{36}$/i)
  assert.equal(line.name, 'Nasi Goreng Putih')
  assert.equal(line.isManual, true)
  assert.equal(statements.filter((sql) => sql.includes('INSERT INTO products')).length, 1)
  assert.equal(statements.some((sql) => sql.includes('INSERT INTO outbox')), false)
})

test('same exact manual name and price reuse one catalog ID within checkout', async () => {
  const { db, statements } = fakeDb()
  const lines = await materializeManualLines(db, [
    { productId: null, isManual: true, name: 'Kopi', price: 12000, qty: 1 },
    { productId: null, isManual: true, name: ' Kopi ', price: 12000, qty: 2 },
  ])

  assert.equal(lines[0]?.productId, lines[1]?.productId)
  assert.equal(statements.filter((sql) => sql.includes('INSERT INTO products')).length, 1)
})

test('manual item does not reuse differently-cased catalog name', async () => {
  const { db, statements } = fakeDb()
  const [line] = await materializeManualLines(db, [{
    productId: null, isManual: true, name: 'kopi', price: 12000, qty: 1,
  }])

  assert.match(line.productId ?? '', /^[0-9a-f-]{36}$/i)
  assert.match(statements.find((sql) => sql.includes('SELECT id FROM products')) ?? '', /WHERE name = \?/)
})

test('manual item lookup reuses exact active catalog product', async () => {
  const { db, statements } = fakeDb([{ id: 'known-product' }])
  const [line] = await materializeManualLines(db, [{
    productId: null, isManual: true, name: 'Roti Cokelat', price: 9000, qty: 1,
  }])

  assert.equal(line.productId, 'known-product')
  assert.equal(statements.some((sql) => sql.includes('INSERT INTO products')), false)
})
