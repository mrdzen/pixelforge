import type { Amount } from '@/types';

// Whole nanodollars from the exact 9-decimal string ("-0.086325000" → -86325000n).
// Only for comparisons: amounts are computed and formatted on the server.
function toNano(amount: Amount): bigint {
    return BigInt(amount.exact.replace('.', ''));
}

export function isLessThan(a: Amount, b: Amount): boolean {
    return toNano(a) < toNano(b);
}
