// SPDX-License-Identifier: AGPL-3.0-or-later

const UNITS = [
    ['year', 365 * 24 * 3600],
    ['month', 30 * 24 * 3600],
    ['week', 7 * 24 * 3600],
    ['day', 24 * 3600],
    ['hour', 3600],
    ['minute', 60],
];

export function relativeTime(value, locale, now = Date.now()) {
    if (!value) {
        return null;
    }
    const time = new Date(value).getTime();
    if (Number.isNaN(time)) {
        return null;
    }

    const seconds = Math.round((time - now) / 1000);
    const format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });
    for (const [unit, size] of UNITS) {
        if (Math.abs(seconds) >= size) {
            return format.format(Math.round(seconds / size), unit);
        }
    }

    return format.format(0, 'minute');
}

export function absoluteTime(value, locale) {
    if (!value) {
        return null;
    }
    const date = new Date(value);

    return Number.isNaN(date.getTime())
        ? null
        : new Intl.DateTimeFormat(locale, { dateStyle: 'long', timeStyle: 'short' }).format(date);
}

export function displayName(user) {
    return user?.name?.trim() || user?.login || '';
}
