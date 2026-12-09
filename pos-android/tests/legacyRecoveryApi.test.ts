import assert from 'node:assert/strict'
import test from 'node:test'
import { ApiClient } from '../src/services/api/client.ts'

const api = new ApiClient({
  baseUrl: () => 'https://back-node.carubra.com/api/v1',
  token: () => 'owner-token',
  deviceId: () => 'device-1',
  storeId: () => null,
  onUnauthorized: () => assert.fail('unexpected session expiry'),
})

const entities = ['categories', 'products', 'media', 'cashier_sessions', 'sales', 'sale_items', 'cashflow_categories', 'cashflow_entries']
const counts = Object.fromEntries(entities.map((entity) => [entity, entity === 'sales' ? 1 : 0]))
const manifest = {
  snapshot_id: 'c8b9d2ea-3de9-4df9-8bbd-45f040e75d5e',
  batch_index: 0,
  batch_count: 1,
  snapshot_entities: counts,
  batch_entities: counts,
  payment_evidence_count: 0,
  unsupported_count: 0,
}
const changes = [{
  id: '99b9d2ea-3de9-4df9-8bbd-45f040e75d5e',
  entity: 'sales',
  entityId: 'sale-1',
  op: 'insert' as const,
  payload: { id: 'sale-1', updated_at: 1700000000000, deleted_at: null, dirty: 0 },
  createdAt: 1700000000000,
}]

test('legacy preview and commit send identical full snapshot and explicit device, Owner, and store context', async () => {
  const requests: Array<{ path: string; body: Record<string, unknown>; headers: Headers }> = []
  const originalFetch = globalThis.fetch
  globalThis.fetch = (async (url, init) => {
    const path = new URL(String(url)).pathname
    requests.push({ path, body: JSON.parse(String(init?.body)), headers: new Headers(init?.headers) })
    const result = path.endsWith('preview')
      ? { preview_token: '22222222-2222-4222-8222-222222222222', expires_at: '2090-01-01T00:00:00Z', store: { id: 7, name: 'Cafe' }, provenance: 'owner_attested', counts: { total: 1, by_entity: counts, already_imported: 1 }, identical: [{ entity: 'sales', id: 'sale-1' }], blocked: [], conflicts: [], can_commit: true }
      : { acked: [changes[0]?.id], rejected: [], snapshot_complete: true }
    return new Response(JSON.stringify(result), { status: 200 })
  }) as typeof fetch
  try {
    const preview = await api.legacyImportPreview({ store_id: '7', device_id: 'device-1', source: { user_id: null, store_id: null, had_previous_sync: false }, attest_target: true, password: 'owner-password', manifest, changes })
    await api.legacyImportCommit({ preview_token: '22222222-2222-4222-8222-222222222222', confirmation_store_id: '7', device_id: 'device-1', password: 'owner-password', manifest, changes })
    assert.deepEqual(preview.identical, [{ entity: 'sales', id: 'sale-1' }])
    assert.equal(preview.counts.already_imported, 1)
    assert.deepEqual(requests.map(({ path }) => path), ['/api/v1/sync/legacy/preview', '/api/v1/sync/legacy/commit'])
    for (const request of requests) {
      assert.equal(request.headers.get('X-Device-Id'), 'device-1')
      assert.equal(request.headers.get('X-Store-Id'), '7')
      assert.equal(request.headers.get('Authorization'), 'Bearer owner-token')
      assert.equal(request.body.device_id, 'device-1')
      assert.deepEqual(request.body.changes, changes)
      assert.deepEqual(request.body.manifest, manifest)
      assert.equal(request.body.password, 'owner-password')
      assert.equal(request.body.id_token, undefined)
    }
  } finally {
    globalThis.fetch = originalFetch
  }
})
