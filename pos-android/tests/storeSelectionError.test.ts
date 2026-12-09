import test from 'node:test'
import assert from 'node:assert/strict'
import { ApiError } from '@/services/api/client'
import { describeStoreSelectionError } from '@/services/auth/storeSelectionError'

test('store selection explains a missing backend route', () => {
  assert.match(describeStoreSelectionError(new ApiError(404, 'Not Found')), /endpoint pemilihan toko/)
})

test('store selection gives recovery guidance for expired session and denied access', () => {
  assert.match(describeStoreSelectionError(new ApiError(401, 'Unauthenticated')), /login kembali/)
  assert.match(describeStoreSelectionError(new ApiError(403, 'Forbidden')), /akses aktif/)
})

test('store selection gives retry guidance for connectivity errors', () => {
  assert.match(describeStoreSelectionError(new ApiError(0, 'Network error')), /koneksi internet/)
  assert.match(describeStoreSelectionError(new Error('SQLite unavailable')), /SQLite unavailable/)
  assert.match(describeStoreSelectionError('unknown'), /Periksa koneksi/)
})
