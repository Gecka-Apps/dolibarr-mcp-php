// SPDX-License-Identifier: AGPL-3.0-or-later

import { readPreference } from './storage.js';

export const THEMES = ['light', 'dark', 'system'];
export const LOCALES = ['en', 'fr'];

export function initialTheme() {
    return readPreference('theme', THEMES, 'system');
}

export function initialLocale() {
    const browser = (globalThis.navigator?.language ?? 'en').slice(0, 2).toLowerCase();
    return readPreference('locale', LOCALES, LOCALES.includes(browser) ? browser : 'en');
}
