export function depositSettlementPlan(balance, refund, deferRemainder = false, abandonment = false) {
  const available = Number(balance)
  const paid = Number(refund)
  if (!Number.isSafeInteger(available) || available < 0 || !Number.isSafeInteger(paid) || paid < 0 || paid > available) {
    return { valid: false, refundAmount: 0, retainedAmount: 0, pendingAmount: available }
  }
  if (abandonment && (paid !== 0 || deferRemainder)) {
    return { valid: false, refundAmount: 0, retainedAmount: 0, pendingAmount: available }
  }
  const retainedAmount = deferRemainder ? 0 : available - paid
  return { valid: true, refundAmount: paid, retainedAmount, pendingAmount: available - paid - retainedAmount }
}
