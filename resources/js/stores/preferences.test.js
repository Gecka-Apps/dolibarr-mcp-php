// SPDX-License-Identifier: AGPL-3.0-or-later

import { nextTick } from 'vue';
import { freshPinia } from '@/test/utils.js';
import { usePreferencesStore } from './preferences.js';

describe('preferences store', () => {
    beforeEach(() => {
        localStorage.clear();
        freshPinia();
    });

    it('starts from the system theme', () => {
        expect(usePreferencesStore().theme).toBe('system');
    });

    it('reads stored choices', () => {
        localStorage.setItem('dolibarr-mcp.theme', 'dark');
        localStorage.setItem('dolibarr-mcp.locale', 'fr');

        const preferences = usePreferencesStore();

        expect(preferences.theme).toBe('dark');
        expect(preferences.locale).toBe('fr');
    });

    it('ignores unknown stored values', () => {
        localStorage.setItem('dolibarr-mcp.theme', 'sepia');

        expect(usePreferencesStore().theme).toBe('system');
    });

    it('persists changes and rejects unknown values', async () => {
        const preferences = usePreferencesStore();

        preferences.setTheme('light');
        preferences.setLocale('fr');
        preferences.setLocale('de');
        await nextTick();

        expect(localStorage.getItem('dolibarr-mcp.theme')).toBe('light');
        expect(localStorage.getItem('dolibarr-mcp.locale')).toBe('fr');
        expect(preferences.locale).toBe('fr');
    });

    it('shares the language with the server in a cookie', async () => {
        localStorage.setItem('dolibarr-mcp.locale', 'en');
        const preferences = usePreferencesStore();

        expect(document.cookie).toContain('locale=en');

        preferences.setLocale('fr');
        await nextTick();

        expect(document.cookie).toContain('locale=fr');
    });
});
