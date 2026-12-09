// SPDX-License-Identifier: AGPL-3.0-or-later

import { ref, watch } from 'vue';
import { defineStore } from 'pinia';
import { writeCookie, writePreference } from '@/utils/storage.js';
import { LOCALES, THEMES, initialLocale, initialTheme } from '@/utils/preferences.js';

export const usePreferencesStore = defineStore('preferences', () => {
    const theme = ref(initialTheme());
    const locale = ref(initialLocale());

    watch(theme, (value) => writePreference('theme', value));
    watch(locale, (value) => writePreference('locale', value));
    // The pages the server renders itself, such as the OAuth consent screen,
    // read the language from this cookie.
    watch(locale, (value) => writeCookie('locale', value), { immediate: true });

    function setTheme(value) {
        if (THEMES.includes(value)) {
            theme.value = value;
        }
    }

    function setLocale(value) {
        if (LOCALES.includes(value)) {
            locale.value = value;
        }
    }

    return { theme, locale, setTheme, setLocale };
});
