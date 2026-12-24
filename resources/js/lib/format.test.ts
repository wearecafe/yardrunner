import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { formatDate, localDay } from './format';

const zone = process.env.TZ;

afterEach(() => {
    process.env.TZ = zone;
    vi.useRealTimers();
});

describe('dates west of UTC', () => {
    it('shows a calendar date as that day', () => {
        process.env.TZ = 'America/Toronto';

        expect(formatDate('2026-12-23')).toBe('Dec 23, 2026');
        expect(formatDate('2026-12-23T00:00:00.000000Z')).toBe('Dec 23, 2026');
        expect(formatDate(null)).toBe('');
    });

    it('shows a timestamp on the day it happened locally', () => {
        process.env.TZ = 'America/Toronto';

        expect(formatDate('2026-12-24T01:30:00.000000Z')).toBe('Dec 23, 2026');
    });

    it('knows it is still today in the evening', () => {
        process.env.TZ = 'America/Toronto';
        vi.useFakeTimers({ now: new Date('2026-12-24T01:30:00Z') });

        expect(localDay()).toBe('2026-12-23');
        expect(localDay(30)).toBe('2027-01-22');
    });
});
