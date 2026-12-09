// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@/i18n/index.js';

/**
 * Turns an ApiError into a sentence for the interface. Server messages are
 * shown for 4xx answers, which carry a reason meant for the user; transport
 * and server failures get a generic explanation instead.
 */
export function describeError(error) {
    const status = error?.status;

    if (status === 0) {
        return t('errors.network');
    }
    if (status === 403) {
        return t('errors.forbidden');
    }
    if (status === 419) {
        return t('errors.sessionExpired');
    }
    // The server answers 502 or 503 when Dolibarr itself fails or is unreachable.
    if (status === 502 || status === 503) {
        return t('errors.dolibarr');
    }
    if (status >= 500) {
        return t('errors.server');
    }
    if (status >= 400 && error.message) {
        return error.message;
    }

    return t('errors.generic');
}

/**
 * Maps Laravel's `{field: [messages]}` onto form fields. Nested keys such as
 * `db.host` are renamed through `rename`; unknown fields are dropped.
 */
export function mapFieldErrors(errors, fields, rename = {}) {
    const mapped = {};

    for (const [key, messages] of Object.entries(errors ?? {})) {
        const field = rename[key] ?? key;
        if (fields.includes(field)) {
            mapped[field] = Array.isArray(messages) ? messages : [String(messages)];
        }
    }

    return mapped;
}
