// SPDX-License-Identifier: AGPL-3.0-or-later

import 'vuetify/styles';
import { createVuetify } from 'vuetify';
import { aliases, mdi } from 'vuetify/iconsets/mdi-svg';
import { en, fr } from 'vuetify/locale';
import { initialLocale, initialTheme } from '@/utils/preferences.js';

const light = {
    dark: false,
    colors: {
        background: '#f2f4f3',
        surface: '#ffffff',
        'surface-variant': '#e3e8e7',
        'on-surface-variant': '#3d4947',
        primary: '#1d5c63',
        'on-primary': '#ffffff',
        secondary: '#4b5d61',
        success: '#2b7a4b',
        warning: '#8f5f00',
        error: '#b3261e',
        info: '#2f5f9e',
    },
};

const dark = {
    dark: true,
    colors: {
        background: '#0f1516',
        surface: '#161e20',
        'surface-variant': '#26302f',
        'on-surface-variant': '#c0cac8',
        primary: '#7cc4cb',
        'on-primary': '#00363b',
        secondary: '#b2c5c9',
        success: '#82d3a0',
        warning: '#e8b85c',
        error: '#f2b8b5',
        info: '#a8c8f5',
    },
};

export function createAppVuetify({ theme = initialTheme(), locale = initialLocale() } = {}) {
    return createVuetify({
        icons: { defaultSet: 'mdi', aliases, sets: { mdi } },
        locale: { locale, fallback: 'en', messages: { en, fr } },
        theme: { defaultTheme: theme, themes: { light, dark } },
        defaults: {
            VTextField: { variant: 'outlined', density: 'comfortable', color: 'primary' },
            VSelect: { variant: 'outlined', density: 'comfortable', color: 'primary' },
            VAutocomplete: { variant: 'outlined', density: 'comfortable', color: 'primary' },
            VSwitch: { color: 'primary', density: 'compact', hideDetails: true, inset: true },
            VBtn: { rounded: 'lg' },
            VCard: { rounded: 'lg' },
        },
    });
}
