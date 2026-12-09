// SPDX-License-Identifier: AGPL-3.0-or-later

import { api } from '@/api/client.js';

/**
 * The time zones the server accepts, from its own time zone database.
 */
export async function fetchTimeZones() {
    const { data } = await api.get('timezones');

    return Array.isArray(data) ? data : [];
}

export function browserTimeZone() {
    return Intl.DateTimeFormat().resolvedOptions().timeZone ?? '';
}

function canonical(zone) {
    try {
        return new Intl.DateTimeFormat('en-US', { timeZone: zone }).resolvedOptions().timeZone;
    } catch {
        return null;
    }
}

/**
 * The zone of the list that names the same zone as `zone`, or an empty
 * string. Browsers can report an older name of a zone (Asia/Calcutta for
 * Asia/Kolkata), so names are also compared in the form the browser gives
 * them.
 */
export function matchTimeZone(zones, zone) {
    if (!zone) {
        return '';
    }
    if (zones.includes(zone)) {
        return zone;
    }

    const target = canonical(zone);

    return (target && zones.find((candidate) => canonical(candidate) === target)) || '';
}
