import assert from 'node:assert/strict'
import test from 'node:test'
import { resolvedOpenBillCustomerName } from '../src/services/openBill.service.ts'

test('settling resumed Open Bill saves current customer name, including explicit clearing', () => {
  assert.equal(resolvedOpenBillCustomerName(' Budi ', 'Rina'), 'Budi')
  assert.equal(resolvedOpenBillCustomerName('', 'Rina'), null)
  assert.equal(resolvedOpenBillCustomerName(null, 'Rina'), null)
  assert.equal(resolvedOpenBillCustomerName(undefined, 'Rina'), 'Rina')
})
