<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useVuelidate } from '@vuelidate/core';
import { helpers } from '@vuelidate/validators';
import { mdiDatabaseOffOutline, mdiDatabasePlusOutline, mdiWeb } from '@mdi/js';
import { SSL_MODES, useSettingsStore } from '@/stores/settings.js';
import { useSessionStore } from '@/stores/session.js';
import { useNotificationsStore } from '@/stores/notifications.js';
import { useServerErrors } from '@/composables/useServerErrors.js';
import { describeError } from '@/utils/errors.js';
import {
    dolibarrApiUrl,
    entity,
    fieldErrors,
    httpsUrl,
    plainApiKey,
    port,
    required,
    tablePrefix,
} from '@/utils/validators.js';
import ApiKeyField from '@/components/ApiKeyField.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import ConnectClaudeCard from '@/components/ConnectClaudeCard.vue';
import TimeZoneField from '@/components/TimeZoneField.vue';
import UpdateCard from '@/components/UpdateCard.vue';

const DB_DEFAULTS = {
    host: 'localhost',
    port: '3306',
    database: '',
    username: '',
    prefix: 'llx_',
    ssl_mode: 'disabled',
    entity: '1',
};
const DB_FIELDS = [
    'host',
    'port',
    'database',
    'username',
    'password',
    'prefix',
    'ssl_mode',
    'entity',
];

const { t } = useI18n();
const store = useSettingsStore();
const session = useSessionStore();
const notifications = useNotificationsStore();

const form = reactive({
    dolibarr_url: '',
    api_key: '',
    timezone: null,
    ...DB_DEFAULTS,
    password: '',
});
const dbEditing = ref(false);
const clearPassword = ref(false);
const snapshot = ref('');

const server = useServerErrors(
    form,
    Object.fromEntries(DB_FIELDS.map((field) => [`db.${field}`, field])),
);

const stored = computed(() => store.settings);
const hasStoredPassword = computed(() => Boolean(stored.value?.db?.has_password));

const urlChanged = computed(
    () =>
        Boolean(stored.value) &&
        dolibarrApiUrl(form.dolibarr_url) !== dolibarrApiUrl(stored.value.dolibarr_url),
);

// The server never sends the stored password to another host or port.
const databaseMoved = computed(() => {
    const db = stored.value?.db;
    if (!db || !hasStoredPassword.value || clearPassword.value) {
        return false;
    }

    return form.host.trim() !== (db.host ?? '') || form.port.trim() !== String(db.port ?? '');
});

const passwordAgain = helpers.withMessage(
    () => t('settings.db.passwordAgain'),
    (value) => helpers.req(value),
);

const rules = computed(() => {
    const base = {
        dolibarr_url: { required, httpsUrl },
        api_key: urlChanged.value ? { required, plainApiKey } : {},
    };
    if (!dbEditing.value) {
        return base;
    }

    return {
        ...base,
        host: { required },
        port: { port },
        database: { required },
        username: { required },
        password: databaseMoved.value ? { passwordAgain } : {},
        prefix: { tablePrefix },
        entity: { entity },
    };
});
const v$ = useVuelidate(rules, form, { $externalResults: server.errors });

const loadError = ref(null);
const formError = ref(null);
const saving = ref(false);
const testing = ref(false);
const testResult = ref(null);
const removeOpen = ref(false);
const removing = ref(false);
const urlConfirmOpen = ref(false);
const dirty = computed(
    () =>
        JSON.stringify(form) !== snapshot.value ||
        clearPassword.value ||
        (dbEditing.value && !store.dbConfigured),
);
const sslItems = computed(() =>
    SSL_MODES.map((value) => ({ value, title: t(`settings.db.ssl.${value}`) })),
);

// Text fields hold strings; the SSL select holds null when no mode is chosen.
function toFormValue(key, value) {
    if (value === null || value === undefined) {
        return key === 'ssl_mode' ? null : '';
    }

    return String(value);
}

function emptyToNull(value) {
    const trimmed = typeof value === 'string' ? value.trim() : value;

    return trimmed === '' || trimmed === undefined ? null : trimmed;
}

/**
 * A configured connection is shown as stored, unset fields left empty. A new
 * one starts from the usual Dolibarr values.
 */
function fill(data) {
    const db = data?.db ?? {};
    form.dolibarr_url = data?.dolibarr_url ?? '';
    form.api_key = '';
    form.timezone = data?.timezone ?? null;
    for (const key of Object.keys(DB_DEFAULTS)) {
        form[key] = data?.db_configured ? toFormValue(key, db[key]) : DB_DEFAULTS[key];
    }
    form.password = '';
    clearPassword.value = false;
    dbEditing.value = Boolean(data?.db_configured);
    snapshot.value = JSON.stringify(form);
    server.clear();
    v$.value.$reset();
}

async function load() {
    loadError.value = null;
    try {
        await store.fetchSettings();
        fill(store.settings);
    } catch (error) {
        if (error.status !== 401 && error.status !== 409) {
            loadError.value = describeError(error);
        }
    }
}

onMounted(load);

function buildPayload() {
    const payload = { dolibarr_url: form.dolibarr_url.trim(), timezone: form.timezone };
    if (urlChanged.value) {
        payload.api_key = form.api_key.trim();
    }
    if (!dbEditing.value) {
        payload.db = null;
        return payload;
    }

    const toNumber = (value) => (emptyToNull(value) === null ? null : Number(value));
    payload.db = {
        host: form.host.trim(),
        port: toNumber(form.port),
        database: form.database.trim(),
        username: form.username.trim(),
        prefix: emptyToNull(form.prefix),
        ssl_mode: form.ssl_mode || null,
        entity: toNumber(form.entity),
    };
    if (form.password !== '') {
        payload.db.password = form.password;
    } else if (clearPassword.value) {
        payload.db.password = '';
    }

    return payload;
}

async function save() {
    formError.value = null;
    testResult.value = null;
    server.clear();
    if (!(await v$.value.$validate())) {
        return;
    }

    if (urlChanged.value) {
        urlConfirmOpen.value = true;
        return;
    }

    await persist();
}

async function persist() {
    const moving = urlChanged.value;

    saving.value = true;
    try {
        fill(await store.save(buildPayload()));
        // The server erased every stored key and kept the one just entered.
        if (moving) {
            await session.refreshUser();
        }
        notifications.notify(moving ? t('settings.urlChange.done') : t('settings.saved'));
    } catch (error) {
        if (error.isValidation) {
            server.apply(error.errors);
            const mapped = Object.keys(server.errors).length > 0;
            formError.value = mapped ? null : error.message;
        } else if (error.status !== 401 && error.status !== 409) {
            formError.value = describeError(error);
        }
    } finally {
        saving.value = false;
        urlConfirmOpen.value = false;
    }
}

function startDatabaseSetup() {
    dbEditing.value = true;
    testResult.value = null;
}

function cancelDatabaseSetup() {
    for (const [key, value] of Object.entries(DB_DEFAULTS)) {
        form[key] = value;
    }
    form.password = '';
    dbEditing.value = false;
    v$.value.$reset();
}

function toggleClearPassword() {
    clearPassword.value = !clearPassword.value;
    form.password = '';
}

async function test() {
    testing.value = true;
    testResult.value = null;
    try {
        testResult.value = await store.testDatabase();
    } catch (error) {
        if (error.status !== 401 && error.status !== 409) {
            testResult.value = { ok: false, message: describeError(error) };
        }
    } finally {
        testing.value = false;
    }
}

async function removeDatabase() {
    removing.value = true;
    try {
        fill(await store.removeDatabase());
        testResult.value = null;
        removeOpen.value = false;
        notifications.notify(t('settings.db.removed'));
    } catch (error) {
        if (error.status !== 401 && error.status !== 409) {
            notifications.notifyError(describeError(error));
        }
    } finally {
        removing.value = false;
    }
}
</script>

<template>
    <div class="app-page">
        <header class="app-page__header">
            <h1>{{ t('settings.title') }}</h1>
        </header>

        <v-alert v-if="loadError" type="error" variant="tonal" class="mb-5">
            {{ t('errors.loadFailed', { reason: loadError }) }}
            <template #append>
                <v-btn variant="text" size="small" @click="load">{{ t('common.retry') }}</v-btn>
            </template>
        </v-alert>

        <div class="settings-grid">
            <div class="settings-grid__aside">
                <ConnectClaudeCard />
                <UpdateCard />
            </div>

            <div v-if="store.loading && !stored" class="app-surface pa-6 settings-grid__main">
                <v-skeleton-loader type="article, paragraph" />
            </div>

            <v-form
                v-else-if="stored"
                class="settings-grid__main"
                novalidate
                @submit.prevent="save"
            >
                <section class="app-surface settings-section" aria-labelledby="dolibarr-title">
                    <header class="settings-section__header">
                        <h2 id="dolibarr-title" class="app-section-title">
                            {{ t('settings.dolibarr.title') }}
                        </h2>
                        <p class="app-muted">{{ t('settings.dolibarr.body') }}</p>
                    </header>
                    <v-text-field
                        v-model="form.dolibarr_url"
                        :label="t('settings.url')"
                        type="url"
                        inputmode="url"
                        :prepend-inner-icon="mdiWeb"
                        :error-messages="fieldErrors(v$.dolibarr_url)"
                        @blur="v$.dolibarr_url.$touch()"
                    />
                    <template v-if="urlChanged">
                        <v-alert
                            type="warning"
                            variant="tonal"
                            density="compact"
                            class="mb-4"
                            data-test="url-change-warning"
                        >
                            {{ t('settings.urlChange.warning') }}
                        </v-alert>
                        <ApiKeyField
                            v-model="form.api_key"
                            :label="t('settings.urlChange.apiKey')"
                            :error-messages="fieldErrors(v$.api_key)"
                            @blur="v$.api_key.$touch()"
                        />
                    </template>
                    <TimeZoneField
                        v-model="form.timezone"
                        :error-messages="server.errors.timezone ?? []"
                        class="mb-4"
                    />
                    <v-alert
                        v-if="!form.timezone"
                        type="warning"
                        variant="tonal"
                        density="compact"
                        class="mb-4"
                        data-test="timezone-missing"
                    >
                        {{ t('settings.timezoneMissing') }}
                    </v-alert>
                </section>

                <section class="app-surface settings-section" aria-labelledby="db-title">
                    <header class="settings-section__header">
                        <h2 id="db-title" class="app-section-title">
                            {{ t('settings.db.title') }}
                        </h2>
                        <p class="app-muted">{{ t('settings.db.body') }}</p>
                    </header>

                    <div v-if="!dbEditing" class="settings-db-empty" data-test="db-empty">
                        <p>{{ t('settings.db.notConfigured') }}</p>
                        <v-btn
                            variant="tonal"
                            color="primary"
                            :prepend-icon="mdiDatabasePlusOutline"
                            @click="startDatabaseSetup"
                        >
                            {{ t('settings.db.configure') }}
                        </v-btn>
                    </div>

                    <template v-else>
                        <div class="settings-db-fields">
                            <v-text-field
                                v-model="form.host"
                                :label="t('settings.db.host')"
                                class="span-3"
                                autocomplete="off"
                                :error-messages="fieldErrors(v$.host)"
                                @blur="v$.host.$touch()"
                            />
                            <v-text-field
                                v-model="form.port"
                                :label="t('settings.db.port')"
                                class="span-1 app-numeric"
                                inputmode="numeric"
                                :error-messages="fieldErrors(v$.port)"
                                @blur="v$.port.$touch()"
                            />
                            <v-text-field
                                v-model="form.database"
                                :label="t('settings.db.database')"
                                class="span-2"
                                autocomplete="off"
                                :error-messages="fieldErrors(v$.database)"
                                @blur="v$.database.$touch()"
                            />
                            <v-text-field
                                v-model="form.username"
                                :label="t('settings.db.username')"
                                class="span-2"
                                autocomplete="off"
                                :error-messages="fieldErrors(v$.username)"
                                @blur="v$.username.$touch()"
                            />
                            <div class="span-4">
                                <v-text-field
                                    v-model="form.password"
                                    :label="t('settings.db.password')"
                                    type="password"
                                    autocomplete="new-password"
                                    :disabled="clearPassword"
                                    :hint="
                                        hasStoredPassword && !clearPassword && !databaseMoved
                                            ? t('settings.db.passwordKeep')
                                            : undefined
                                    "
                                    :persistent-hint="hasStoredPassword"
                                    :error-messages="fieldErrors(v$.password)"
                                />
                                <div v-if="hasStoredPassword" class="settings-password-note">
                                    <span v-if="clearPassword" class="text-warning">
                                        {{ t('settings.db.passwordWillClear') }}
                                    </span>
                                    <v-btn
                                        variant="text"
                                        size="small"
                                        density="comfortable"
                                        @click="toggleClearPassword"
                                    >
                                        {{
                                            clearPassword
                                                ? t('settings.db.passwordUndo')
                                                : t('settings.db.passwordClear')
                                        }}
                                    </v-btn>
                                </div>
                            </div>
                            <v-text-field
                                v-model="form.prefix"
                                :label="t('settings.db.prefix')"
                                class="span-1 app-mono"
                                autocomplete="off"
                                :error-messages="fieldErrors(v$.prefix)"
                                @blur="v$.prefix.$touch()"
                            />
                            <v-text-field
                                v-model="form.entity"
                                :label="t('settings.db.entity')"
                                class="span-1 app-numeric"
                                inputmode="numeric"
                                :hint="t('settings.db.entityHint')"
                                :error-messages="fieldErrors(v$.entity)"
                                @blur="v$.entity.$touch()"
                            />
                            <v-select
                                v-model="form.ssl_mode"
                                :label="t('settings.db.sslMode')"
                                :items="sslItems"
                                class="span-2"
                                clearable
                                :error-messages="server.errors.ssl_mode ?? []"
                            />
                        </div>

                        <v-alert
                            v-if="testResult"
                            :type="testResult.ok ? 'success' : 'error'"
                            variant="tonal"
                            density="compact"
                            class="mt-2"
                            role="status"
                            data-test="test-result"
                        >
                            {{ testResult.message }}
                        </v-alert>

                        <div class="settings-db-actions">
                            <template v-if="store.dbConfigured">
                                <v-btn
                                    variant="outlined"
                                    :loading="testing"
                                    :disabled="dirty"
                                    data-test="test-db"
                                    @click="test"
                                >
                                    {{ t('settings.db.test') }}
                                </v-btn>
                                <span v-if="dirty" class="app-muted text-body-small">
                                    {{ t('settings.db.testSaveFirst') }}
                                </span>
                                <v-spacer />
                                <v-btn
                                    variant="text"
                                    color="error"
                                    :prepend-icon="mdiDatabaseOffOutline"
                                    @click="removeOpen = true"
                                >
                                    {{ t('settings.db.remove') }}
                                </v-btn>
                            </template>
                            <v-btn v-else variant="text" @click="cancelDatabaseSetup">
                                {{ t('settings.db.cancelSetup') }}
                            </v-btn>
                        </div>
                    </template>
                </section>

                <v-alert v-if="formError" type="error" variant="tonal" class="mb-4">
                    {{ formError }}
                </v-alert>

                <div class="settings-footer">
                    <v-btn
                        type="submit"
                        color="primary"
                        size="large"
                        flat
                        :loading="saving"
                        :disabled="!dirty"
                    >
                        {{ t('settings.save') }}
                    </v-btn>
                </div>
            </v-form>
        </div>

        <ConfirmDialog
            v-model="removeOpen"
            :title="t('settings.db.removeTitle')"
            :text="t('settings.db.removeBody')"
            :confirm-label="t('settings.db.removeConfirm')"
            :loading="removing"
            @confirm="removeDatabase"
        />

        <ConfirmDialog
            v-model="urlConfirmOpen"
            :title="t('settings.urlChange.confirmTitle')"
            :text="t('settings.urlChange.confirmBody')"
            :confirm-label="t('settings.urlChange.confirm')"
            :loading="saving"
            @confirm="persist"
        />
    </div>
</template>

<style scoped>
.settings-grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 20rem;
    grid-template-areas: 'main aside';
    gap: 1.5rem;
    align-items: start;
}

.settings-grid__main {
    grid-area: main;
    display: grid;
    gap: 1.25rem;
    max-width: 44rem;
}

.settings-grid__aside {
    grid-area: aside;
    display: grid;
    gap: 1.25rem;
    position: sticky;
    top: calc(var(--v-layout-top, 64px) + 1.5rem);
}

.settings-section {
    padding: 1.25rem 1.25rem 0.75rem;
}

.settings-section__header {
    margin-bottom: 1.25rem;
}

.settings-section__header p {
    margin-top: 0.25rem;
    font-size: 0.875rem;
    max-width: var(--app-prose-width);
}

.settings-db-empty {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 0.75rem 1rem;
    padding: 1rem;
    margin-bottom: 0.5rem;
    border: 1px dashed rgba(var(--v-border-color), 0.3);
    border-radius: 10px;
}

.settings-db-fields {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    column-gap: 1rem;
    row-gap: 0.25rem;
}

.span-1 {
    grid-column: span 1;
}

.span-2 {
    grid-column: span 2;
}

.span-3 {
    grid-column: span 3;
}

.span-4 {
    grid-column: span 4;
}

.settings-password-note {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 0.5rem;
    margin: -0.25rem 0 0.75rem;
    font-size: 0.8125rem;
}

.settings-db-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.5rem 0.75rem;
    padding: 0.75rem 0 0.5rem;
}

.settings-footer {
    display: flex;
    justify-content: flex-end;
}

@media (max-width: 959.98px) {
    .settings-grid {
        grid-template-columns: minmax(0, 1fr);
        grid-template-areas: 'aside' 'main';
    }

    .settings-grid__aside {
        position: static;
    }
}

/* The two cards of the aside would not fit a short viewport while stuck. */
@media (max-height: 47.98rem) {
    .settings-grid__aside {
        position: static;
    }
}

@media (max-width: 599.98px) {
    .settings-db-fields {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .span-3,
    .span-4 {
        grid-column: span 2;
    }

    .span-2 {
        grid-column: span 2;
    }
}
</style>
