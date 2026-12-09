// SPDX-License-Identifier: AGPL-3.0-or-later

import {
    mdiAccountKeyOutline,
    mdiCalculatorVariantOutline,
    mdiDatabaseOutline,
    mdiDeleteForeverOutline,
    mdiPencilOutline,
} from '@mdi/js';

/**
 * The five grants, in display order. `needsAccess`: meaningless without
 * `can_use`. `needsDatabase`: only usable once a database connection is set.
 */
export const PERMISSIONS = [
    { field: 'can_use', icon: mdiAccountKeyOutline, needsAccess: false, needsDatabase: false },
    { field: 'can_write', icon: mdiPencilOutline, needsAccess: true, needsDatabase: false },
    {
        field: 'can_delete',
        icon: mdiDeleteForeverOutline,
        needsAccess: true,
        needsDatabase: false,
    },
    { field: 'can_sql', icon: mdiDatabaseOutline, needsAccess: true, needsDatabase: true },
    {
        field: 'can_accounting',
        icon: mdiCalculatorVariantOutline,
        needsAccess: true,
        needsDatabase: true,
    },
];

/**
 * Why a permission switch cannot be changed for this user, as an i18n key,
 * or null when it can.
 */
export function blockedReason(permission, user, dbConfigured) {
    if (permission.needsDatabase && !dbConfigured) {
        return 'permissions.needsDatabase';
    }
    if (permission.needsAccess && !user.can_use) {
        return 'permissions.needsAccess';
    }

    return null;
}
