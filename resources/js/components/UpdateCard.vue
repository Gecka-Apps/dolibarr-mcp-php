<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mdiOpenInNew, mdiRefresh, mdiShieldCheckOutline, mdiTrayArrowDown } from '@mdi/js';
import { useUpdateStore } from '@/stores/update.js';
import { describeError } from '@/utils/errors.js';
import { absoluteTime, relativeTime } from '@/utils/format.js';

const ALGORITHMS = { ed25519: 'Ed25519', 'ml-dsa-87': 'ML-DSA-87' };

const { t, locale } = useI18n();
const store = useUpdateStore();

const loadError = ref(null);
const actionError = ref(null);

const status = computed(() => store.status);
const update = computed(() => store.update);
const failed = computed(() => update.value?.phase === 'failed');

const percent = computed(() => {
    const progress = update.value?.progress;
    if (!progress?.total) {
        return null;
    }

    return Math.min(100, Math.floor((progress.done / progress.total) * 100));
});

const summary = computed(() => {
    const current = status.value;
    if (current.update_available) {
        return t('update.available', { version: current.latest.version });
    }
    if (current.check_error) {
        return t(`update.checkError.${current.check_error}`);
    }

    return current.latest ? t('update.upToDate') : null;
});

function algorithms(list) {
    const names = list.map((algorithm) => ALGORITHMS[algorithm] ?? algorithm);

    return new Intl.ListFormat(locale.value, { type: 'conjunction' }).format(names);
}

function reasonOf(error) {
    return error.status === 401 || error.status === 409 ? null : describeError(error);
}

async function load() {
    loadError.value = null;
    try {
        await store.load();
    } catch (error) {
        loadError.value = reasonOf(error);
    }
}

async function run(action) {
    actionError.value = null;
    try {
        await action();
    } catch (error) {
        actionError.value = reasonOf(error);
    }
}

onMounted(load);
</script>

<template>
    <section class="app-surface update-card" aria-labelledby="update-title">
        <h2 id="update-title" class="app-section-title mb-3">{{ t('update.title') }}</h2>

        <v-skeleton-loader v-if="store.loading && !status" type="paragraph" />

        <v-alert
            v-else-if="loadError"
            type="error"
            variant="tonal"
            density="compact"
            data-test="update-load-error"
        >
            {{ loadError }}
            <template #append>
                <v-btn variant="text" size="small" @click="load">{{ t('common.retry') }}</v-btn>
            </template>
        </v-alert>

        <template v-else-if="status">
            <dl class="update-facts">
                <div class="update-facts__row">
                    <dt>{{ t('update.installed') }}</dt>
                    <dd class="app-mono" data-test="installed">{{ status.installed }}</dd>
                </div>
                <div v-if="status.latest" class="update-facts__row">
                    <dt>{{ t('update.latest') }}</dt>
                    <dd>
                        <span class="app-mono" data-test="latest">{{ status.latest.version }}</span>
                        <a
                            :href="status.latest.notes_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="update-notes"
                            data-test="notes"
                        >
                            {{ t('update.notes') }}
                            <v-icon :icon="mdiOpenInNew" size="x-small" />
                        </a>
                    </dd>
                </div>
            </dl>

            <template v-if="!store.running && store.reloading === null">
                <p v-if="summary" class="update-summary" data-test="summary">{{ summary }}</p>
                <p v-if="status.checked_at" class="app-muted update-note">
                    {{ t('update.checked', { when: relativeTime(status.checked_at, locale) }) }}
                </p>
            </template>

            <v-alert
                v-if="status.blockers.length > 0"
                type="info"
                variant="tonal"
                density="compact"
                class="mt-3"
                data-test="blockers"
            >
                <p v-for="blocker in status.blockers" :key="blocker">
                    {{ t(`update.blockers.${blocker}`) }}
                </p>
            </v-alert>

            <div v-if="store.running" class="update-progress" role="status" data-test="progress">
                <div class="update-progress__label">
                    <span>{{
                        t(`update.phase.${update.phase}`, { version: update.version })
                    }}</span>
                    <span v-if="percent !== null" class="app-numeric">
                        {{ t('update.percent', { n: percent }) }}
                    </span>
                </div>
                <v-progress-linear
                    :model-value="percent ?? 0"
                    :indeterminate="percent === null"
                    color="primary"
                    height="6"
                    rounded
                />
            </div>

            <p v-if="update?.verified_by?.length" class="update-verified" data-test="verified">
                <v-icon :icon="mdiShieldCheckOutline" size="small" color="success" />
                {{ t('update.verifiedBy', { algorithms: algorithms(update.verified_by) }) }}
            </p>

            <v-alert
                v-if="failed"
                type="error"
                variant="tonal"
                density="compact"
                class="mt-3"
                data-test="failed"
            >
                {{ t('update.failed', { version: update.version, reason: update.error }) }}
            </v-alert>

            <v-alert
                v-if="store.stalled"
                type="warning"
                variant="tonal"
                density="compact"
                class="mt-3"
                data-test="stalled"
            >
                {{ t('update.stalled', { reason: describeError(store.stalled) }) }}
                <template #append>
                    <v-btn variant="text" size="small" data-test="resume" @click="store.drive()">
                        {{ t('update.resume') }}
                    </v-btn>
                </template>
            </v-alert>

            <v-alert
                v-if="store.reloading"
                type="success"
                variant="tonal"
                density="compact"
                class="mt-3"
                role="status"
                data-test="reloading"
            >
                {{ t('update.reloading', { version: store.reloading }) }}
            </v-alert>

            <v-alert
                v-if="actionError"
                type="error"
                variant="tonal"
                density="compact"
                class="mt-3"
                data-test="update-error"
            >
                {{ actionError }}
            </v-alert>

            <p
                v-if="status.last_update && !store.running && store.reloading === null"
                class="app-muted update-note update-last"
                data-test="last-update"
            >
                {{
                    t('update.lastUpdate', {
                        from: status.last_update.from,
                        when: absoluteTime(status.last_update.finished_at * 1000, locale),
                        algorithms: algorithms(status.last_update.verified_by),
                    })
                }}
            </p>

            <div v-if="store.reloading === null" class="update-actions">
                <v-btn
                    v-if="store.canInstall"
                    color="primary"
                    flat
                    :prepend-icon="mdiTrayArrowDown"
                    :loading="store.starting"
                    data-test="install"
                    @click="run(store.install)"
                >
                    {{
                        t(failed ? 'update.retry' : 'update.install', {
                            version: status.latest.version,
                        })
                    }}
                </v-btn>
                <v-btn
                    v-if="!status.blockers.includes('no_https')"
                    variant="text"
                    :prepend-icon="mdiRefresh"
                    :loading="store.checking"
                    :disabled="store.running || store.starting"
                    data-test="check"
                    @click="run(store.check)"
                >
                    {{ t('update.check') }}
                </v-btn>
            </div>
        </template>
    </section>
</template>

<style scoped>
.update-card {
    padding: 1.25rem;
}

.update-facts__row {
    display: grid;
    grid-template-columns: minmax(5rem, 40%) 1fr;
    gap: 1rem;
    padding: 0.5rem 0;
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    font-size: 0.9375rem;
}

.update-facts__row dt {
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.update-facts__row dd {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 0.25rem 0.75rem;
    overflow-wrap: anywhere;
}

.update-notes {
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
    font-size: 0.8125rem;
    color: rgb(var(--v-theme-primary));
}

.update-summary {
    margin-top: 0.75rem;
    font-size: 0.875rem;
}

.update-note {
    margin-top: 0.25rem;
    font-size: 0.8125rem;
}

.update-last {
    margin-top: 0.75rem;
}

.update-progress {
    display: grid;
    gap: 0.5rem;
    margin-top: 0.875rem;
}

.update-progress__label {
    display: flex;
    justify-content: space-between;
    gap: 0.75rem;
    font-size: 0.875rem;
}

.update-verified {
    display: flex;
    align-items: center;
    gap: 0.375rem;
    margin-top: 0.75rem;
    font-size: 0.8125rem;
}

.update-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.5rem;
    margin-top: 1rem;
}
</style>
