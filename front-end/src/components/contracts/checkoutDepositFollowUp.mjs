export function checkoutDepositFollowUp(held, rows, settlements) {
  if (settlements.some(row => row.confirmation_state === 'NEEDS_OWNER_CONFIRMATION')) return 'confirm-none'
  if (held > 0) return 'pending'
  if (settlements.some(row => row.deposit_status === 'NO_HELD_DEPOSIT_CONFIRMED')) return 'confirmed-none'
  const received = rows.some(row => row.event === 'RECEIVED')
  return received ? 'settled' : 'none'
}
