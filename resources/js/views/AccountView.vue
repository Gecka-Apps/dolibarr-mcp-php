<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { mdiCheckCircle, mdiMinusCircleOutline } from '@mdi/js';
import { useSessionStore } from '@/stores/session.js';
import { PERMISSIONS } from '@/utils/permissions.js';
import { absoluteTime, displayName, relativeTime } from '@/utils/format.js';
import ConnectClaudeCard from '@/components/ConnectClaudeCard.vue';

const { t, locale } = useI18n();
const session = useSessionStore();

const user = computed(() => session.user ?? {});

const facts = computed(() => [
    { label: 'account.login', value: user.value.login, mono: true },
    { label: 'account.email', value: user.value.email || null },
    { label: 'account.dolibarrId', value: user.value.dolibarr_id, numeric: true },
    {
        label: 'account.lastSeen',
        value: relativeTime(user.value.last_seen_at, locale.value) ?? t('common.never'),
        title: absoluteTime(user.value.last_seen_at, locale.value),
    },
    {
        label: 'account.key',
        value: user.value.has_api_key ? t('account.keyStored') : t('account.keyMissing'),
    },
    {
        label: 'account.role',
        value: user.value.is_admin ? t('account.roleAdmin') : t('account.roleUser'),
    },
]);
</script>

<template>
    <div class="app-page">
        <header class="app-page__header">
            <h1>{{ t('account.title') }}</h1>
            <p>{{ displayName(user) }}</p>
        </header>

        <v-alert
            v-if="!user.can_use"
            type="warning"
            variant="tonal"
            class="mb-5 account-notice"
            data-test="no-access"
        >
            {{ t('account.noAccess') }}
        </v-alert>
        <ConnectClaudeCard v-else class="mb-5 account-connect" />

        <div class="account-grid">
            <section class="app-surface account-section" aria-labelledby="account-details">
                <h2 id="account-details" class="app-section-title mb-3">
                    {{ t('account.details') }}
                </h2>
                <dl class="account-facts">
                    <div v-for="fact in facts" :key="fact.label" class="account-facts__row">
                        <dt>{{ t(fact.label) }}</dt>
                        <dd
                            :class="{ 'app-mono': fact.mono, 'app-numeric': fact.numeric }"
                            :title="fact.title ?? undefined"
                        >
                            {{ fact.value ?? '' }}
                        </dd>
                    </div>
                </dl>
            </section>

            <section class="app-surface account-section" aria-labelledby="account-permissions">
                <h2 id="account-permissions" class="app-section-title mb-3">
                    {{ t('account.permissions') }}
                </h2>
                <ul class="account-permissions">
                    <li
                        v-for="permission in PERMISSIONS"
                        :key="permission.field"
                        :class="{ 'is-granted': user[permission.field] }"
                        :data-permission="permission.field"
                    >
                        <v-icon
                            :icon="user[permission.field] ? mdiCheckCircle : mdiMinusCircleOutline"
                            :color="user[permission.field] ? 'success' : undefined"
                            size="20"
                            class="account-permissions__icon"
                        />
                        <div>
                            <div class="account-permissions__title">
                                {{ t(`permissions.${permission.field}.label`) }}
                                <span class="account-permissions__state">
                                    {{
                                        user[permission.field]
                                            ? t('account.granted')
                                            : t('account.denied')
                                    }}
                                </span>
                            </div>
                            <p class="app-muted">
                                {{ t(`permissions.${permission.field}.description`) }}
                            </p>
                        </div>
                    </li>
                </ul>
                <p class="app-muted text-body-small mt-4">{{ t('account.grantedBy') }}</p>
            </section>
        </div>
    </div>
</template>

<style scoped>
.account-notice {
    max-width: 52rem;
}

.account-connect {
    max-width: 64rem;
}

.account-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 1.25rem;
    align-items: start;
    max-width: 64rem;
}

.account-section {
    padding: 1.25rem;
}

.account-facts__row {
    display: grid;
    grid-template-columns: minmax(8rem, 40%) 1fr;
    gap: 1rem;
    padding: 0.625rem 0;
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    font-size: 0.9375rem;
}

.account-facts__row dt {
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.account-facts__row dd {
    overflow-wrap: anywhere;
}

.account-permissions {
    list-style: none;
    display: grid;
    gap: 1rem;
}

.account-permissions li {
    display: flex;
    gap: 0.75rem;
}

.account-permissions__icon {
    flex: none;
    margin-top: 1px;
    opacity: 0.6;
}

.is-granted .account-permissions__icon {
    opacity: 1;
}

.account-permissions__title {
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 0.5rem;
    font-weight: 550;
}

.account-permissions__state {
    font-size: 0.8125rem;
    font-weight: 400;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.is-granted .account-permissions__state {
    color: rgb(var(--v-theme-success));
}

.account-permissions p {
    font-size: 0.875rem;
    margin-top: 0.125rem;
}

@media (max-width: 959.98px) {
    .account-grid {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>
