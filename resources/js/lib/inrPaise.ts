// Display and input helpers for INR_PAISE wallets (stored as integer paise). Other unit codes are plain counts.
const group = new Intl.NumberFormat('en-IN');

export function formatPaise(paise: number): string {
    const abs = Math.abs(paise);
    const rem = abs % 100;
    return `${paise < 0 ? '−' : ''}₹${group.format(Math.trunc(abs / 100))}.${String(rem).padStart(2, '0')}`;
}

export function parseRupeesToPaise(input: string): number | null {
    const match = /^(0|[1-9]\d{0,9})(\.\d{1,2})?$/.exec(input);
    if (!match) return null;
    return Number(match[1]) * 100 + Number((match[2] ?? '.').slice(1).padEnd(2, '0'));
}

/** A balance without a unit suffix. */
export function formatBalance(value: number, unitCode: string): string {
    return unitCode === 'INR_PAISE' ? formatPaise(value) : group.format(value);
}

/** An amount with its unit: the rupee sign for INR, otherwise the unit code. */
export function formatUnits(value: number, unitCode: string): string {
    return unitCode === 'INR_PAISE' ? formatPaise(value) : `${group.format(value)} ${unitCode}`;
}
