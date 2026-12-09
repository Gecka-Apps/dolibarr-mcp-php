<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useUsersStore } from '@/stores/users.js';
import { useNotificationsStore } from '@/stores/notifications.js';
import { describeError } from '@/utils/errors.js';
import { displayName } from '@/utils/format.js';

const open = defineModel({ type: Boolean, default: false });
const { t } = useI18n();
const users = useUsersStore();
const notifications = useNotificationsStore();

const selected = ref(null);
const loading = ref(false);
const submitting = ref(false);
const loadError = ref(null);
const fieldError = ref([]);

const items = computed(() =>
    [...users.candidates].sort(
        (a, b) => Number(b.active) - Number(a.active) || a.login.localeCompare(b.login),
    ),
);
const hasActiveCandidate = computed(() => items.value.some((candidate) => candidate.active));

function itemProps(candidate) {
    const details = [candidate.login, candidate.email].filter(Boolean);
    if (!candidate.active) {
        details.push(t('users.addDialog.inactive'));
    } else if (candidate.is_admin) {
        details.push(t('common.administrator'));
    }

    return {
        title: displayName(candidate),
        subtitle: details.join(', '),
        disabled: !candidate.active,
    };
}

function filter(value, query, item) {
    const candidate = item?.raw;
    if (!candidate) {
        return false;
    }
    const needle = query.toLocaleLowerCase();

    return [candidate.login, candidate.name, candidate.email].some((field) =>
        field?.toLocaleLowerCase().includes(needle),
    );
}

async function load() {
    loading.value = true;
    loadError.value = null;
    try {
        await users.fetchCandidates();
    } catch (error) {
        loadError.value = describeError(error);
    } finally {
        loading.value = false;
    }
}

watch(open, (isOpen) => {
    if (isOpen) {
        selected.value = null;
        fieldError.value = [];
        load();
    }
});

async function submit() {
    if (selected.value === null) {
        fieldError.value = [t('validation.required')];
        return;
    }

    submitting.value = true;
    fieldError.value = [];
    try {
        const user = await users.addUser(selected.value);
        notifications.notify(t('users.added', { name: displayName(user) }));
        open.value = false;
    } catch (error) {
        if (error.isValidation) {
            fieldError.value = error.errors.dolibarr_id ?? [error.message];
        } else if (error.status !== 401 && error.status !== 409) {
            fieldError.value = [describeError(error)];
        }
    } finally {
        submitting.value = false;
    }
}
</script>

<template>
    <v-dialog v-model="open" max-width="520" :persistent="submitting">
        <v-card :title="t('users.addDialog.title')" class="pa-2">
            <v-form novalidate @submit.prevent="submit">
                <v-card-text class="pt-2">
                    <p class="app-muted mb-5">{{ t('users.addDialog.body') }}</p>

                    <v-alert v-if="loadError" type="error" variant="tonal" density="compact">
                        {{ loadError }}
                        <template #append>
                            <v-btn variant="text" size="small" @click="load">
                                {{ t('common.retry') }}
                            </v-btn>
                        </template>
                    </v-alert>

                    <v-alert
                        v-else-if="!loading && !hasActiveCandidate"
                        type="info"
                        variant="tonal"
                        density="compact"
                    >
                        {{ t('users.addDialog.noCandidates') }}
                    </v-alert>

                    <v-autocomplete
                        v-else
                        v-model="selected"
                        :items="items"
                        :item-props="itemProps"
                        item-value="dolibarr_id"
                        :custom-filter="filter"
                        :label="t('users.addDialog.field')"
                        :loading="loading"
                        :disabled="loading"
                        :error-messages="fieldError"
                        autofocus
                        @update:model-value="fieldError = []"
                    />
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn variant="text" :disabled="submitting" @click="open = false">
                        {{ t('common.cancel') }}
                    </v-btn>
                    <v-btn
                        type="submit"
                        color="primary"
                        variant="flat"
                        :loading="submitting"
                        :disabled="loading || !hasActiveCandidate"
                    >
                        {{ t('users.addDialog.submit') }}
                    </v-btn>
                </v-card-actions>
            </v-form>
        </v-card>
    </v-dialog>
</template>
