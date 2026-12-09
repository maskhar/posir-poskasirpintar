import assert from 'node:assert/strict'
import test from 'node:test'
import { mayCreateStore, mayEditStore } from '../src/services/stores/storePermissions.ts'

test('outlet creation follows any-owner or platform-superadmin access', () => {
  assert.equal(mayCreateStore([{ role: 'cashier' }], 'cashier'), false)
  assert.equal(mayCreateStore([{ role: 'owner' }, { role: 'cashier' }], 'cashier'), true)
  assert.equal(mayCreateStore([], 'superadmin'), true)
})

test('outlet metadata editing is restricted to owner membership for that outlet', () => {
  assert.equal(mayEditStore('owner'), true)
  assert.equal(mayEditStore('cashier'), false)
  assert.equal(mayEditStore('superadmin'), false)
})

