<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { mdiInformationOutline } from '@mdi/js';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();
</script>

<template>
    <aside class="key-help">
        <v-icon :icon="mdiInformationOutline" size="20" class="key-help__icon" />
        <div>
            <h2 class="key-help__title">{{ t('apiKeyHelp.title') }}</h2>
            <p>{{ t('apiKeyHelp.body') }}</p>
            <p class="app-muted">{{ t('apiKeyHelp.module') }}</p>
        </div>
    </aside>
</template>

<style scoped>
.key-help {
    display: flex;
    gap: 0.75rem;
    padding: 1rem 1.125rem;
    border-radius: 10px;
    background: rgba(var(--v-theme-primary), 0.07);
    font-size: 0.875rem;
    line-height: 1.55;
}

.key-help__icon {
    flex: none;
    margin-top: 1px;
    color: rgb(var(--v-theme-primary));
}

.key-help__title {
    font-size: 0.875rem;
    font-weight: 600;
    margin-bottom: 0.25rem;
}

.key-help p + p {
    margin-top: 0.375rem;
}
</style>
