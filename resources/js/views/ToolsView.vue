<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mdiMagnify } from '@mdi/js';
import { useToolsStore } from '@/stores/tools.js';
import { useSessionStore } from '@/stores/session.js';
import { describeError } from '@/utils/errors.js';

const { t, te, locale } = useI18n();
const tools = useToolsStore();
const session = useSessionStore();

const query = ref('');
const loadError = ref(null);
const refused = ref(false);

const noAccess = computed(() => !session.user?.can_use || refused.value);

async function load() {
    loadError.value = null;
    try {
        await tools.fetchTools();
    } catch (error) {
        if (error.status === 403) {
            refused.value = true;
        } else if (error.status !== 401 && error.status !== 409) {
            loadError.value = describeError(error);
        }
    }
}

onMounted(() => {
    if (!noAccess.value) {
        load();
    }
});

// The filter ignores case and accents.
function fold(text) {
    return (text ?? '')
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLowerCase();
}

function domainLabel(domain) {
    const key = `tools.domains.${domain}`;

    return te(key) ? t(key) : domain.replace(/(?<=[a-z])(?=[A-Z])/g, ' ');
}

const needle = computed(() => fold(query.value).trim());

const matching = computed(() =>
    needle.value === ''
        ? tools.tools
        : tools.tools.filter(
              (tool) =>
                  fold(tool.name).includes(needle.value) ||
                  fold(tool.description).includes(needle.value),
          ),
);

const groups = computed(() => {
    const byDomain = new Map();
    for (const tool of matching.value) {
        if (!byDomain.has(tool.domain)) {
            byDomain.set(tool.domain, []);
        }
        byDomain.get(tool.domain).push(tool);
    }

    return [...byDomain]
        .map(([domain, list]) => ({
            domain,
            label: domainLabel(domain),
            tools: list.sort((a, b) => a.name.localeCompare(b.name)),
        }))
        .sort((a, b) => a.label.localeCompare(b.label, locale.value));
});

const count = computed(() => {
    const total = tools.tools.length;

    return needle.value === ''
        ? t('tools.count', total)
        : t('tools.countFiltered', { shown: matching.value.length, total }, total);
});
</script>

<template>
    <div class="app-page">
        <header class="app-page__header">
            <h1>{{ t('tools.title') }}</h1>
            <p v-if="!noAccess" data-test="intro">{{ t('tools.intro') }}</p>
            <p v-if="tools.loaded && !noAccess" class="app-numeric" data-test="count">
                {{ count }}
            </p>
        </header>

        <v-alert
            v-if="noAccess"
            type="warning"
            variant="tonal"
            class="mb-5 tools-notice"
            data-test="no-access"
        >
            {{ t('account.noAccess') }}
        </v-alert>

        <template v-else>
            <v-alert
                v-if="loadError"
                type="error"
                variant="tonal"
                class="mb-5"
                data-test="load-error"
            >
                {{ t('errors.loadFailed', { reason: loadError }) }}
                <template #append>
                    <v-btn variant="text" size="small" :loading="tools.loading" @click="load">
                        {{ t('common.retry') }}
                    </v-btn>
                </template>
            </v-alert>

            <div v-if="tools.loading && !tools.loaded" class="app-surface pa-6">
                <v-skeleton-loader type="list-item-two-line@4" />
            </div>

            <div
                v-else-if="tools.loaded && tools.tools.length === 0"
                class="app-surface tools-empty"
                data-test="empty"
            >
                <p>{{ t('tools.empty') }}</p>
            </div>

            <template v-else-if="tools.loaded">
                <v-text-field
                    v-model="query"
                    :label="t('tools.filter')"
                    :prepend-inner-icon="mdiMagnify"
                    clearable
                    hide-details
                    autocomplete="off"
                    spellcheck="false"
                    class="tools-filter mb-5"
                    data-test="filter"
                />

                <div
                    v-if="groups.length === 0"
                    class="app-surface tools-empty"
                    data-test="no-match"
                >
                    <p>{{ t('tools.noMatch', { query: query.trim() }) }}</p>
                </div>

                <div class="tools-groups">
                    <section
                        v-for="group in groups"
                        :key="group.domain"
                        class="app-surface tools-group"
                        :aria-labelledby="`tools-${group.domain}`"
                        :data-domain="group.domain"
                    >
                        <h2
                            :id="`tools-${group.domain}`"
                            class="app-section-title tools-group__title"
                        >
                            {{ group.label }}
                            <span class="app-muted app-numeric">{{ group.tools.length }}</span>
                        </h2>
                        <ul class="tools-list">
                            <li
                                v-for="tool in group.tools"
                                :key="tool.name"
                                class="tools-list__item"
                                :data-tool="tool.name"
                            >
                                <span class="app-mono tools-list__name">{{ tool.name }}</span>
                                <p class="tools-list__description" lang="en">
                                    {{ tool.description }}
                                </p>
                            </li>
                        </ul>
                    </section>
                </div>
            </template>
        </template>
    </div>
</template>

<style scoped>
.tools-notice {
    max-width: 52rem;
}

.tools-filter {
    max-width: 28rem;
}

.tools-empty {
    padding: 2.5rem 1.5rem;
    text-align: center;
}

.tools-empty p {
    max-width: var(--app-prose-width);
    margin-inline: auto;
}

.tools-groups {
    display: grid;
    gap: 1rem;
}

.tools-group {
    padding: 1.25rem 1.25rem 0.5rem;
}

.tools-group__title {
    display: flex;
    align-items: baseline;
    gap: 0.5rem;
    margin-bottom: 0.5rem;
}

.tools-group__title span {
    font-size: 0.875rem;
    font-weight: 400;
}

.tools-list {
    list-style: none;
}

.tools-list__item {
    display: grid;
    grid-template-columns: 16rem minmax(0, 1fr);
    align-items: baseline;
    gap: 1.5rem;
    padding: 0.75rem 0;
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    font-size: 0.9375rem;
}

.tools-list__name {
    font-weight: 550;
    overflow-wrap: anywhere;
}

.tools-list__description {
    margin: 0;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
    line-height: 1.5;
}

@media (max-width: 767.98px) {
    .tools-list__item {
        grid-template-columns: minmax(0, 1fr);
        gap: 0.25rem;
    }
}
</style>
