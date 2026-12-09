// SPDX-License-Identifier: AGPL-3.0-or-later

import { helpers, required as baseRequired } from '@vuelidate/validators';
import { t } from '@/i18n/index.js';

// Messages are functions so they follow the current language.

export const required = helpers.withMessage(() => t('validation.required'), baseRequired);

export const httpsUrl = helpers.withMessage(
    () => t('validation.url'),
    (value) => {
        if (!helpers.req(value)) {
            return true;
        }
        try {
            const url = new URL(value.trim());
            return url.protocol === 'https:' && url.host !== '';
        } catch {
            return false;
        }
    },
);

/**
 * Refuses the encrypted form in which Dolibarr stores API keys, which its
 * user card shows when it cannot decrypt the key. Same prefixes as the
 * server.
 */
export const plainApiKey = helpers.withMessage(
    () => t('validation.encryptedApiKey'),
    (value) =>
        !helpers.req(value) ||
        !/^(?:(?:dolcrypt|dolobfuscation)[^:]*|crypted):/i.test(String(value).trim()),
);

/**
 * The base URL of the Dolibarr REST API an address leads to, as the server
 * stores it: query and fragment dropped, ending in /api/index.php.
 */
export function dolibarrApiUrl(value) {
    const url = String(value ?? '')
        .trim()
        .split('#')[0]
        .split('?')[0]
        .replace(/\/+$/, '');

    if (/\/api\/index\.php$/i.test(url)) {
        return url;
    }

    return /\/api$/i.test(url) ? `${url}/index.php` : `${url}/api/index.php`;
}

const integerBetween = (min, max) => (value) =>
    !helpers.req(value) ||
    (/^\d+$/.test(String(value).trim()) && Number(value) >= min && Number(value) <= max);

export const port = helpers.withMessage(() => t('validation.port'), integerBetween(1, 65535));

export const entity = helpers.withMessage(
    () => t('validation.entity'),
    integerBetween(1, Number.MAX_SAFE_INTEGER),
);

export const tablePrefix = helpers.withMessage(
    () => t('validation.prefix'),
    (value) => !helpers.req(value) || /^\w+$/.test(value),
);

/**
 * Messages for one Vuelidate field, client rules and server errors merged,
 * in the shape Vuetify's `error-messages` prop expects.
 */
export function fieldErrors(field) {
    return field.$errors.map((error) => String(error.$message));
}
