import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import test from 'node:test'

test('server-authorized Void persists without outbox and rejects unresolved changes', () => {
  const result = spawnSync(process.execPath, [
    '--experimental-transform-types', '--import', './tests/registerAliases.mjs',
    './tests/fixtures/saleVerifiedVoid.ts',
  ], { cwd: process.cwd(), encoding: 'utf8' })
  assert.equal(result.status, 0, `${result.stdout}\n${result.stderr}`)
  assert.match(result.stdout, /void-persistence-ok/)
})
