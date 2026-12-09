import assert from 'node:assert/strict'
import { test } from 'node:test'
import { checkoutDepositFollowUp } from './checkoutDepositFollowUp.mjs'

test('checkout follow-up distinguishes confirmed zero deposit from outstanding deposit', () => {
  assert.equal(checkoutDepositFollowUp(0, [], [{ confirmation_state: 'CONFIRMED', deposit_status: 'NO_HELD_DEPOSIT_CONFIRMED' }]), 'confirmed-none')
  assert.equal(checkoutDepositFollowUp(0, [], [{ confirmation_state: 'NEEDS_OWNER_CONFIRMATION' }]), 'confirm-none')
  assert.equal(checkoutDepositFollowUp(3000000, [{ event: 'RECEIVED' }], [{ deposit_status: 'PENDING_MANUAL_REVIEW' }]), 'pending')
  assert.equal(checkoutDepositFollowUp(0, [{ event: 'RECEIVED' }, { event: 'REFUNDED' }], [{ deposit_status: 'SETTLED_BY_OWNER' }]), 'settled')
  assert.equal(checkoutDepositFollowUp(0, [{ event: 'RECEIVED' }, { event: 'RETAINED' }], [{ deposit_status: 'SETTLED_BY_OWNER' }]), 'settled')
  assert.equal(checkoutDepositFollowUp(0, [{ event: 'RECEIVED' }, { event: 'REFUNDED' }, { event: 'RETAINED' }], [{ deposit_status: 'SETTLED_BY_OWNER' }]), 'settled')
})
