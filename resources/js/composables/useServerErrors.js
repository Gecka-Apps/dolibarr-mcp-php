// SPDX-License-Identifier: AGPL-3.0-or-later

import { reactive, watch } from 'vue';
import { mapFieldErrors } from '@/utils/errors.js';

/**
 * Server-side field errors for a form, in the shape Vuelidate takes as
 * `$externalResults`. An error disappears as soon as its field is edited.
 */
export function useServerErrors(state, rename = {}) {
    const fields = Object.keys(state);
    const errors = reactive({});

    for (const field of fields) {
        watch(
            () => state[field],
            () => {
                delete errors[field];
            },
        );
    }

    function apply(serverErrors) {
        clear();
        Object.assign(errors, mapFieldErrors(serverErrors, fields, rename));
    }

    function clear() {
        for (const key of Object.keys(errors)) {
            delete errors[key];
        }
    }

    return { errors, apply, clear };
}
