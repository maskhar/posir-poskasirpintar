import assert from 'node:assert/strict'
import test from 'node:test'
import { calendarMonthRange } from '../src/lib/dateRange.ts'
import { dayKey } from '../src/lib/datetime.ts'

test('calendar month range includes full prior month and caps current month at today', () => {
  const now = new Date(2026, 11, 7, 15, 30).getTime()
  const prior = calendarMonthRange('2026-11', now)
  const current = calendarMonthRange('2026-12', now)
  assert.equal(dayKey(prior.from), '2026-11-01')
  assert.equal(dayKey(prior.to), '2026-11-30')
  assert.equal(dayKey(current.from), '2026-12-01')
  assert.equal(dayKey(current.to), '2026-12-07')
})

test('invalid month input falls back to current calendar month', () => {
  const now = new Date(2026, 0, 15, 9).getTime()
  const range = calendarMonthRange('2026-13', now)
  assert.equal(dayKey(range.from), '2026-01-01')
  assert.equal(dayKey(range.to), '2026-01-15')
})
