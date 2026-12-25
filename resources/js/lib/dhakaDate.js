/**
 * Shared Asia/Dhaka date helper for frontend forms & filters.
 * Never use `new Date().toISOString().slice(0, 10)` (that returns UTC date,
 * which is yesterday between 00:00 and 05:59 Bangladesh time).
 */

export const DHAKA_TZ = 'Asia/Dhaka';

export function dhakaDate(date = new Date()) {
    const d = date instanceof Date ? date : new Date(date);
    if (Number.isNaN(d.getTime())) return dhakaToday();
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: DHAKA_TZ,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).formatToParts(d);
    const y = parts.find((p) => p.type === 'year')?.value;
    const m = parts.find((p) => p.type === 'month')?.value;
    const day = parts.find((p) => p.type === 'day')?.value;
    return `${y}-${m}-${day}`;
}

export function dhakaToday() {
    return dhakaDate(new Date());
}
