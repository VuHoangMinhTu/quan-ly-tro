import test from 'node:test'
import assert from 'node:assert/strict'
import { depositSettlementPlan } from './depositSettlement.mjs'

test('full refund, full retention and split never exceed the actual balance', () => {
  assert.deepEqual(depositSettlementPlan(1000, 1000), { valid: true, refundAmount: 1000, retainedAmount: 0, pendingAmount: 0 })
  assert.deepEqual(depositSettlementPlan(1000, 0), { valid: true, refundAmount: 0, retainedAmount: 1000, pendingAmount: 0 })
  assert.deepEqual(depositSettlementPlan(1000, 400), { valid: true, refundAmount: 400, retainedAmount: 600, pendingAmount: 0 })
  assert.deepEqual(depositSettlementPlan(1000, 400, true), { valid: true, refundAmount: 400, retainedAmount: 0, pendingAmount: 600 })
})

test('abandonment retains the entire balance and disallows a refund', () => {
  assert.deepEqual(depositSettlementPlan(1000, 0, false, true), { valid: true, refundAmount: 0, retainedAmount: 1000, pendingAmount: 0 })
  assert.equal(depositSettlementPlan(1000, 1, false, true).valid, false)
  assert.equal(depositSettlementPlan(1000, 0, true, true).valid, false)
})

test('zero receipt and invalid amounts remain distinct', () => {
  assert.deepEqual(depositSettlementPlan(0, 0), { valid: true, refundAmount: 0, retainedAmount: 0, pendingAmount: 0 })
  for (const amount of [-1, 1001, 0.5, 'oops']) {
    assert.equal(depositSettlementPlan(1000, amount).valid, false)
  }
})
