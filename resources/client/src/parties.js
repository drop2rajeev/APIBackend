// The two pages over the parties table: their API path, the access area and the words they use.
export const PARTY_ROLES = {
    customers: { area: 'customers', single: 'customer', title: 'Customers', listPath: '/customers', pagePath: '/customer', isMoney: false },
    vendors: { area: 'vendors', single: 'vendor', title: 'Vendors', listPath: '/vendors', pagePath: '/vendor', isMoney: true },
};

/** How a balance reads (+ = the party owes the business): a customer's "₹150 due", a vendor's "₹150 to pay". */
export function balanceText(amount, formatMoney, role) {
    const value = Number(amount ?? 0);
    if (value === 0) {
        return 'Settled';
    }

    if (role === 'vendors') {
        return value < 0 ? `${formatMoney(-value)} to pay` : `${formatMoney(value)} advance paid`;
    }

    return value > 0 ? `${formatMoney(value)} due` : `${formatMoney(-value)} advance`;
}
