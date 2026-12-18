const OPERATING_ZONE = 'Asia/Jakarta';

const absolute = new Map<string, Intl.DateTimeFormat>();
const relative = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });

/** One absolute format for every screen, such as "17 Dec 2026, 08:44 WIB". */
export function formatTime(
    value: string,
    timeZone: string = OPERATING_ZONE,
): string {
    const jakarta = timeZone === OPERATING_ZONE;
    let format = absolute.get(timeZone);
    if (format === undefined) {
        format = new Intl.DateTimeFormat('en-GB', {
            timeZone,
            day: 'numeric',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            ...(jakarta ? {} : { timeZoneName: 'short' }),
        });
        absolute.set(timeZone, format);
    }

    return format.format(new Date(value)) + (jakarta ? ' WIB' : '');
}

const dayFormat = new Intl.DateTimeFormat('en-CA', {
    timeZone: OPERATING_ZONE,
});

/** A calendar day in the operating zone as "2026-12-18", counted from today. */
export function dayString(daysAgo = 0): string {
    return dayFormat.format(new Date(Date.now() - daysAgo * 86_400_000));
}

const shortFormat = new Intl.DateTimeFormat('en-GB', {
    timeZone: OPERATING_ZONE,
    day: 'numeric',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
});

/** A compact time for chart axes, such as "15 Dec, 08:00". */
export function formatShort(seconds: number): string {
    return shortFormat.format(new Date(seconds * 1000));
}

/** A compact time range for a chart bucket in the operating zone. */
export function formatShortRange(start: number, end: number): string {
    return (
        shortFormat.formatRange(new Date(start * 1000), new Date(end * 1000)) +
        ' WIB'
    );
}

/** "3 minutes ago" within a day, the absolute time after that. */
export function formatRelative(value: string, now: number): string {
    const seconds = Math.round((new Date(value).getTime() - now) / 1000);
    const distance = Math.abs(seconds);

    if (distance < 45) {
        return 'just now';
    }
    if (distance < 3600) {
        return relative.format(Math.round(seconds / 60), 'minute');
    }
    if (distance < 86_400) {
        return relative.format(Math.round(seconds / 3600), 'hour');
    }

    return formatTime(value);
}
