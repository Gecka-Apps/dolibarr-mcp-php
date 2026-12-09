<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { mdiConnection } from '@mdi/js';
import { useI18n } from 'vue-i18n';

defineProps({
    tagline: { type: Boolean, default: false },
});

const { t } = useI18n();
</script>

<template>
    <div class="app-brand">
        <span class="app-brand__mark" aria-hidden="true">
            <v-icon :icon="mdiConnection" size="18" />
        </span>
        <span class="app-brand__text">
            <span class="app-brand__name">{{ t('app.name') }}</span>
            <span v-if="tagline" class="app-brand__tagline">{{ t('app.tagline') }}</span>
        </span>
    </div>
</template>

<style scoped>
.app-brand {
    display: flex;
    align-items: center;
    gap: 0.625rem;
    min-width: 0;
}

.app-brand__mark {
    display: inline-grid;
    place-items: center;
    flex: none;
    width: 30px;
    height: 30px;
    border-radius: 8px;
    background: rgb(var(--v-theme-primary));
    color: rgb(var(--v-theme-on-primary));
}

.app-brand__text {
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.app-brand__name {
    font-weight: 650;
    font-size: 1rem;
    letter-spacing: -0.005em;
    white-space: nowrap;
}

.app-brand__tagline {
    font-size: 0.8125rem;
    color: rgba(var(--v-theme-on-background), var(--v-medium-emphasis-opacity));
}
</style>
