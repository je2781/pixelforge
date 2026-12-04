/**
 * Money arrives from the server as integer nanodollars (1e-9 USD) and is only
 * turned into a string for display, so nothing is lost to floating point.
 */
const NANOS_PER_DOLLAR = 1_000_000_000;

/**
 * Format nanodollars as US dollars. Without `decimals` the amount is exact,
 * with trailing zeros trimmed (at least cents). With `decimals` it is rounded
 * half up to that many places, for estimates.
 */
export function formatUsd(nanos: number | null | undefined, decimals?: number): string {
    if (nanos === null || nanos === undefined) {
        return '—';
    }

    const sign = nanos < 0 ? '-' : '';
    let abs = Math.abs(nanos);

    if (decimals !== undefined) {
        const step = 10 ** (9 - decimals);
        abs = Math.floor((abs + step / 2) / step) * step;
    }

    const whole = Math.floor(abs / NANOS_PER_DOLLAR).toLocaleString('en-US');
    let fraction = String(abs % NANOS_PER_DOLLAR).padStart(9, '0');
    fraction = decimals !== undefined ? fraction.slice(0, decimals) : fraction.replace(/0+$/, '');

    return `${sign}$${whole}.${fraction.padEnd(2, '0')}`;
}

/** Parse an exact decimal dollar string such as "12.50" into nanodollars. */
export function decimalToNanos(dollars: string): number {
    const [whole, fraction = ''] = dollars.split('.');

    return Number(whole) * NANOS_PER_DOLLAR + Number(fraction.padEnd(9, '0').slice(0, 9));
}

export function withMarkup(nanos: number, percent: number): number {
    return Math.floor((nanos * (100 + percent) + 99) / 100);
}
