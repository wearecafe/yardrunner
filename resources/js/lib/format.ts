const moneyFormatters = new Map<string, Intl.NumberFormat>();

export function formatMoney(cents: number, currency = 'CAD'): string {
    let formatter = moneyFormatters.get(currency);

    if (!formatter) {
        formatter = new Intl.NumberFormat('en-CA', {
            style: 'currency',
            currency,
            currencyDisplay: 'narrowSymbol',
        });
        moneyFormatters.set(currency, formatter);
    }

    return formatter.format(cents / 100);
}

/** Cents to a plain "1234.50" for form inputs. */
export function centsToInput(cents: number | null | undefined): string {
    return cents === null || cents === undefined
        ? ''
        : (cents / 100).toFixed(2);
}

/** "12.500" → "12.5", "640.000" → "640". */
export function formatQuantity(quantity: string | number | null): string {
    if (quantity === null || quantity === '') {
        return '';
    }

    return Number(quantity).toLocaleString('en-CA', {
        maximumFractionDigits: 3,
    });
}

/** A calendar date from the server: "2026-12-23", or that at midnight UTC. */
const calendarDate = /^\d{4}-\d{2}-\d{2}(T00:00:00(\.0+)?Z)?$/;

/**
 * "Dec 23, 2026". A calendar date (an invoice's due date) is that day
 * everywhere; read as a moment, midnight UTC is still the day before in
 * Ontario. Timestamps show the day they fell on for the person looking.
 */
export function formatDate(value: string | null): string {
    if (!value) {
        return '';
    }

    return new Date(value).toLocaleDateString('en-CA', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        timeZone: calendarDate.test(value) ? 'UTC' : undefined,
    });
}

/** Today or a day from now as "2026-12-23", on the person's own calendar. */
export function localDay(daysFromNow = 0): string {
    const day = new Date();
    day.setDate(day.getDate() + daysFromNow);

    return `${day.getFullYear()}-${String(day.getMonth() + 1).padStart(2, '0')}-${String(day.getDate()).padStart(2, '0')}`;
}

const unitLabels: Record<string, string> = {
    each: 'each',
    pallet: 'pallet',
    cube: 'cube',
    bag: 'bag',
    bundle: 'bundle',
    tonne: 'tonne',
    cubic_yard: 'cu yd',
    sq_ft: 'sq ft',
    lin_ft: 'lin ft',
};

export function unitLabel(unit: string): string {
    return unitLabels[unit] ?? unit;
}

/** "Thu Oct 29, 7:00 am" in the yard's time zone. */
export function formatDateTime(
    value: string | null,
    timeZone?: string,
): string {
    if (!value) {
        return '';
    }

    const date = new Date(value);
    const day = date.toLocaleDateString('en-CA', {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        timeZone,
    });
    const time = date
        .toLocaleTimeString('en-CA', {
            hour: 'numeric',
            minute: '2-digit',
            timeZone,
        })
        .replace('a.m.', 'am')
        .replace('p.m.', 'pm');

    return `${day}, ${time}`;
}

/** A datetime-local input value ("2026-10-29T07:00") in a time zone. */
export function toLocalInputIn(value: string | null, timeZone: string): string {
    if (!value) {
        return '';
    }

    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(new Date(value));
    const get = (type: string) => parts.find((p) => p.type === type)?.value;

    return `${get('year')}-${get('month')}-${get('day')}T${get('hour')}:${get('minute')}`;
}

const relative = new Intl.RelativeTimeFormat('en-CA', { numeric: 'auto' });

/** "4 minutes ago", "yesterday", "3 weeks ago"; "Never" for null. */
export function formatAgo(value: string | null, never = 'Never'): string {
    if (!value) {
        return never;
    }

    const seconds = (new Date(value).getTime() - Date.now()) / 1000;
    const steps: [Intl.RelativeTimeFormatUnit, number][] = [
        ['year', 31_536_000],
        ['month', 2_592_000],
        ['week', 604_800],
        ['day', 86_400],
        ['hour', 3_600],
        ['minute', 60],
    ];

    for (const [unit, size] of steps) {
        if (Math.abs(seconds) >= size) {
            return relative.format(Math.round(seconds / size), unit);
        }
    }

    return 'just now';
}

/** 0.124 → "+12%", -0.3 → "−30%". */
export function formatChange(change: number | null): string {
    if (change === null || !Number.isFinite(change)) {
        return '—';
    }

    const pct = Math.round(change * 100);

    return pct > 0 ? `+${pct}%` : pct < 0 ? `−${Math.abs(pct)}%` : '0%';
}

/** Whole dollars for big figures: 1234567 cents → "$12,346". */
export function formatWholeMoney(cents: number, currency = 'CAD'): string {
    return new Intl.NumberFormat('en-CA', {
        style: 'currency',
        currency,
        currencyDisplay: 'narrowSymbol',
        maximumFractionDigits: 0,
    }).format(cents / 100);
}
