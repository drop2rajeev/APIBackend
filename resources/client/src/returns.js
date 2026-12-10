/** Return status => [badge class, label], in flow order. */
export const RETURN_STATUSES = {
    requested: ['warn', 'Requested'],
    approved: ['warn', 'Approved'],
    received: ['warn', 'Received'],
    refunded: ['ok', 'Refunded'],
    rejected: ['', 'Rejected'],
};

/** How a received return is settled => label; credit note and account need a customer. */
export const REFUND_METHODS = {
    cash: 'Cash',
    bank: 'Bank transfer',
    credit_note: 'Credit note',
    account: 'Keep on account',
};
