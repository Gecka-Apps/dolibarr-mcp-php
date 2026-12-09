<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useDisplay } from 'vuetify';
import { mdiAccountPlusOutline, mdiDatabaseAlertOutline, mdiTrashCanOutline } from '@mdi/js';
import { useUsersStore } from '@/stores/users.js';
import { useSettingsStore } from '@/stores/settings.js';
import { useSessionStore } from '@/stores/session.js';
import { useNotificationsStore } from '@/stores/notifications.js';
import { PERMISSIONS } from '@/utils/permissions.js';
import { describeError } from '@/utils/errors.js';
import { absoluteTime, displayName, relativeTime } from '@/utils/format.js';
import PermissionSwitch from '@/components/PermissionSwitch.vue';
import AddUserDialog from '@/components/AddUserDialog.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';

const { t, locale } = useI18n();
const { mdAndUp } = useDisplay();
const users = useUsersStore();
const settings = useSettingsStore();
const session = useSessionStore();
const notifications = useNotificationsStore();

const loadError = ref(null);
const addOpen = ref(false);
const pendingRemoval = ref(null);
const removing = ref(false);

// The access table stays usable when settings cannot be read: database
// permissions are then shown as unavailable.
const dbConfigured = computed(() => settings.dbConfigured);
const showDatabaseNotice = computed(() => settings.settings !== null && !settings.dbConfigured);

const handledGlobally = (error) => error.status === 401 || error.status === 409;

async function load() {
    loadError.value = null;
    const [usersResult] = await Promise.allSettled([users.fetchUsers(), settings.fetchSettings()]);
    if (usersResult.status === 'rejected' && !handledGlobally(usersResult.reason)) {
        loadError.value = describeError(usersResult.reason);
    }
}

onMounted(load);

function lastSeen(user) {
    return relativeTime(user.last_seen_at, locale.value) ?? t('common.never');
}

function isSelf(user) {
    return user.id === session.user?.id;
}

async function toggle(user, field, value) {
    try {
        await users.setPermission(user.id, field, value);
    } catch (error) {
        if (!handledGlobally(error)) {
            notifications.notifyError(t('users.saveFailed', { reason: describeError(error) }));
        }
    }
}

const removalOpen = computed({
    get: () => pendingRemoval.value !== null,
    set: (value) => {
        if (!value) {
            pendingRemoval.value = null;
        }
    },
});

async function confirmRemoval() {
    const user = pendingRemoval.value;
    removing.value = true;
    try {
        await users.removeUser(user.id);
        notifications.notify(t('users.removed', { name: displayName(user) }));
        pendingRemoval.value = null;
    } catch (error) {
        if (!handledGlobally(error)) {
            notifications.notifyError(describeError(error));
        }
    } finally {
        removing.value = false;
    }
}
</script>

<template>
    <div class="app-page">
        <header class="app-page__header users-header">
            <div>
                <h1>{{ t('users.title') }}</h1>
                <p>{{ t('users.intro') }}</p>
            </div>
            <v-btn
                color="primary"
                flat
                :prepend-icon="mdiAccountPlusOutline"
                data-test="add-user"
                @click="addOpen = true"
            >
                {{ t('users.add') }}
            </v-btn>
        </header>

        <v-alert
            v-if="showDatabaseNotice"
            type="info"
            variant="tonal"
            :icon="mdiDatabaseAlertOutline"
            class="mb-5"
            data-test="database-notice"
        >
            {{ t('users.databaseMissing') }}
            <template #append>
                <v-btn :to="{ name: 'settings' }" variant="text" size="small">
                    {{ t('users.openSettings') }}
                </v-btn>
            </template>
        </v-alert>

        <v-alert v-if="loadError" type="error" variant="tonal" class="mb-5">
            {{ t('errors.loadFailed', { reason: loadError }) }}
            <template #append>
                <v-btn variant="text" size="small" @click="load">{{ t('common.retry') }}</v-btn>
            </template>
        </v-alert>

        <div v-if="users.loading && !users.loaded" class="app-surface pa-6">
            <v-skeleton-loader type="table-row@4" />
        </div>

        <div
            v-else-if="users.loaded && users.users.length === 0"
            class="app-surface users-empty"
            data-test="empty"
        >
            <p>{{ t('users.empty') }}</p>
            <v-btn color="primary" variant="tonal" class="mt-4" @click="addOpen = true">
                {{ t('users.add') }}
            </v-btn>
        </div>

        <div v-else-if="users.loaded && mdAndUp" class="app-surface users-table">
            <v-table density="comfortable">
                <thead>
                    <tr>
                        <th scope="col">{{ t('users.user') }}</th>
                        <th scope="col">{{ t('users.lastSeen') }}</th>
                        <th scope="col">{{ t('users.key') }}</th>
                        <th
                            v-for="permission in PERMISSIONS"
                            :key="permission.field"
                            scope="col"
                            class="users-table__permission"
                        >
                            <span class="users-table__permission-head">
                                <v-icon :icon="permission.icon" size="18" />
                                {{ t(`permissions.${permission.field}.label`) }}
                            </span>
                        </th>
                        <th scope="col" class="users-table__actions">
                            <span class="d-sr-only">{{ t('users.actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="user in users.users" :key="user.id" :data-user="user.id">
                        <td>
                            <div class="users-identity">
                                <span class="users-identity__name">
                                    {{ displayName(user) }}
                                    <v-chip
                                        v-if="isSelf(user)"
                                        size="x-small"
                                        variant="tonal"
                                        class="ml-1"
                                    >
                                        {{ t('users.you') }}
                                    </v-chip>
                                    <v-chip
                                        v-if="user.is_admin"
                                        size="x-small"
                                        variant="tonal"
                                        color="primary"
                                        class="ml-1"
                                    >
                                        {{ t('common.administrator') }}
                                    </v-chip>
                                </span>
                                <span class="app-muted app-mono">{{ user.login }}</span>
                            </div>
                        </td>
                        <td class="app-numeric">
                            <span :title="absoluteTime(user.last_seen_at, locale) ?? undefined">
                                {{ lastSeen(user) }}
                            </span>
                        </td>
                        <td>
                            <span v-if="user.has_api_key" class="users-key users-key--stored">
                                {{ t('users.keyStored') }}
                            </span>
                            <span v-else class="users-key" :title="t('users.keyMissingHint')">
                                {{ t('users.keyMissing') }}
                            </span>
                        </td>
                        <td
                            v-for="permission in PERMISSIONS"
                            :key="permission.field"
                            class="users-table__permission"
                        >
                            <PermissionSwitch
                                :user="user"
                                :permission="permission"
                                :db-configured="dbConfigured"
                                :saving="users.isSaving(user.id, permission.field)"
                                @change="(value) => toggle(user, permission.field, value)"
                            />
                        </td>
                        <td class="users-table__actions">
                            <v-btn
                                v-if="!isSelf(user)"
                                :icon="mdiTrashCanOutline"
                                variant="text"
                                size="small"
                                :aria-label="t('users.remove', { name: displayName(user) })"
                                data-test="remove"
                                @click="pendingRemoval = user"
                            />
                        </td>
                    </tr>
                </tbody>
            </v-table>
        </div>

        <ul v-else-if="users.loaded" class="users-cards">
            <li
                v-for="user in users.users"
                :key="user.id"
                class="app-surface users-card"
                :data-user="user.id"
            >
                <div class="users-card__head">
                    <div class="users-identity">
                        <span class="users-identity__name">
                            {{ displayName(user) }}
                            <v-chip v-if="isSelf(user)" size="x-small" variant="tonal" class="ml-1">
                                {{ t('users.you') }}
                            </v-chip>
                        </span>
                        <span class="app-muted app-mono">{{ user.login }}</span>
                    </div>
                    <v-btn
                        v-if="!isSelf(user)"
                        :icon="mdiTrashCanOutline"
                        variant="text"
                        size="small"
                        :aria-label="t('users.remove', { name: displayName(user) })"
                        data-test="remove"
                        @click="pendingRemoval = user"
                    />
                </div>
                <dl class="users-card__facts">
                    <div>
                        <dt>{{ t('users.lastSeen') }}</dt>
                        <dd class="app-numeric">{{ lastSeen(user) }}</dd>
                    </div>
                    <div>
                        <dt>{{ t('users.key') }}</dt>
                        <dd>
                            {{ user.has_api_key ? t('users.keyStored') : t('users.keyMissing') }}
                        </dd>
                    </div>
                </dl>
                <div class="users-card__permissions">
                    <PermissionSwitch
                        v-for="permission in PERMISSIONS"
                        :key="permission.field"
                        :user="user"
                        :permission="permission"
                        :db-configured="dbConfigured"
                        :saving="users.isSaving(user.id, permission.field)"
                        show-label
                        @change="(value) => toggle(user, permission.field, value)"
                    />
                </div>
            </li>
        </ul>

        <AddUserDialog v-model="addOpen" />

        <ConfirmDialog
            v-model="removalOpen"
            :title="t('users.removeTitle', { name: displayName(pendingRemoval) })"
            :text="t('users.removeBody', { name: displayName(pendingRemoval) })"
            :confirm-label="t('users.removeConfirm')"
            :loading="removing"
            @confirm="confirmRemoval"
        />
    </div>
</template>

<style scoped>
.users-header {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
}

.users-table {
    overflow: hidden;
}

.users-table :deep(table) {
    min-width: 860px;
}

.users-table :deep(th) {
    font-size: 0.8125rem;
    font-weight: 600 !important;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
    white-space: nowrap;
}

.users-table__permission {
    width: 1%;
    text-align: center !important;
    white-space: nowrap;
}

.users-table__permission-head {
    display: inline-flex;
    flex-direction: column;
    align-items: center;
    gap: 2px;
    padding-block: 0.5rem;
}

.users-table__actions {
    width: 1%;
    text-align: end !important;
}

.users-identity {
    display: flex;
    flex-direction: column;
    padding-block: 0.5rem;
    line-height: 1.35;
}

.users-identity__name {
    font-weight: 550;
}

.users-identity .app-mono {
    font-size: 0.8125rem;
}

.users-key {
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
    font-size: 0.875rem;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.users-key::before {
    content: '';
    width: 7px;
    height: 7px;
    border-radius: 50%;
    border: 1.5px solid currentColor;
}

.users-key--stored {
    color: rgb(var(--v-theme-success));
}

.users-key--stored::before {
    background: currentColor;
}

.users-empty {
    padding: 2.5rem 1.5rem;
    text-align: center;
}

.users-empty p {
    max-width: var(--app-prose-width);
    margin-inline: auto;
}

.users-cards {
    list-style: none;
    display: grid;
    gap: 0.75rem;
}

.users-card {
    padding: 0.75rem 1rem 1rem;
}

.users-card__head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
}

.users-card__facts {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem 1.5rem;
    margin: 0.25rem 0 0.75rem;
    font-size: 0.875rem;
}

.users-card__facts dt {
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
    font-size: 0.75rem;
}

.users-card__permissions {
    display: grid;
    gap: 0.25rem;
    padding-top: 0.5rem;
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
