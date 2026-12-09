import assert from 'node:assert/strict'
import test from 'node:test'
import { VOID_NON_CASH_RETURN_GUIDANCE } from '../src/lib/voidReturnGuidance.ts'

test('non-cash Void guidance says provider refund happens outside app, not through a nonexistent flow', () => {
  assert.match(VOID_NON_CASH_RETURN_GUIDANCE, /QRIS, transfer, atau EDC/)
  assert.match(VOID_NON_CASH_RETURN_GUIDANCE, /penyedia pembayaran asal di luar aplikasi/)
  assert.doesNotMatch(VOID_NON_CASH_RETURN_GUIDANCE, /refund terpisah|proses refund/i)
})
