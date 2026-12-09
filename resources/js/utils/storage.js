// SPDX-License-Identifier: AGPL-3.0-or-later

// localStorage throws in some private modes and when site data is blocked:
// preferences then simply fall back to their defaults.

const PREFIX = 'dolibarr-mcp.';

export function readPreference(key, allowed, fallback) {
    try {
        const value = window.localStorage.getItem(PREFIX + key);
        return allowed.includes(value) ? value : fallback;
    } catch {
        return fallback;
    }
}

/**
 * A cookie readable by the server for a year, on the whole site.
 */
export function writeCookie(name, value) {
    const secure = window.location.protocol === 'https:' ? '; secure' : '';
    document.cookie = `${name}=${encodeURIComponent(value)}; path=/; max-age=31536000; samesite=lax${secure}`;
}

export function writePreference(key, value) {
    try {
        window.localStorage.setItem(PREFIX + key, value);
    } catch {
        // Not persisted; the choice still applies to the current page.
    }
}
