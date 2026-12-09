import assert from 'node:assert/strict'
import test from 'node:test'
import { formatSafeDateTime } from '@/lib/datetime'

test('formats numeric-string epoch milliseconds from the local SQLite Void row', () => {
  assert.notEqual(formatSafeDateTime('1796559720000'), 'Waktu tidak tersedia')
})

test('formats ISO timestamps returned by the Void audit API', () => {
  assert.notEqual(formatSafeDateTime('2026-12-06T05:42:00.000Z'), 'Waktu tidak tersedia')
})

test('uses a visible fallback for malformed or unsupported timestamps', () => {
  assert.equal(formatSafeDateTime('not-a-date'), 'Waktu tidak tersedia')
  assert.equal(formatSafeDateTime(Number.NaN), 'Waktu tidak tersedia')
})
