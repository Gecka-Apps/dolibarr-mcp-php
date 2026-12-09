// SPDX-License-Identifier: AGPL-3.0-or-later

import { createI18n } from 'vue-i18n';
import { initialLocale } from '@/utils/preferences.js';
import en from './en.js';
import fr from './fr.js';

export const i18n = createI18n({
    legacy: false,
    locale: initialLocale(),
    fallbackLocale: 'en',
    messages: { en, fr },
});

export const t = (...args) => i18n.global.t(...args);
