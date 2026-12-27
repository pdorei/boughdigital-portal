/** "A$1,250.00" style amounts; null when the figure is unknown. */
export function formatMoney(value, currency = 'AUD', digits = 2) {
    if (value === null || value === undefined || value === '') return '—';

    return Number(value).toLocaleString('en-AU', { style: 'currency', currency, currencyDisplay: currency === 'AUD' ? 'narrowSymbol' : 'code', minimumFractionDigits: digits, maximumFractionDigits: digits });
}

export function monthName(number, style = 'short') {
    return new Date(Date.UTC(2026, number - 1, 1)).toLocaleDateString('en-GB', { month: style, timeZone: 'UTC' });
}
