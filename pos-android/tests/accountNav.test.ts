import assert from 'node:assert/strict'
import test from 'node:test'
import { visibleNavItems } from '../src/components/layout/navItems.ts'
import { cashierAllowedPath } from '../src/services/auth/onboardingAccess.ts'

test('Owner sees one Akun entry that opens Settings in primary navigation', () => {
  const items = visibleNavItems(false, true)
  const accountItems = items.filter((item) => item.label === 'Akun')

  assert.equal(accountItems.length, 1)
  assert.equal(accountItems[0]?.to, '/settings')
  assert.equal(items.some((item) => item.to === '/attendance'), false)
})

test('cashier sees one Akun entry that opens cloud account actions', () => {
  const items = visibleNavItems(true, true)
  const accountItems = items.filter((item) => item.label === 'Akun')

  assert.equal(accountItems.length, 1)
  assert.equal(accountItems[0]?.to, '/connect')
  assert.equal(cashierAllowedPath('/connect'), true)
  assert.equal(items.some((item) => item.to === '/attendance'), true)
})

test('employee sees attendance and account only', () => {
  const items = visibleNavItems(false, true, true)
  assert.deepEqual(items.map((item) => item.to), ['/attendance', '/attendance/account'])
})
