<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { mdiThemeLightDark, mdiWeatherNight, mdiWeatherSunny } from '@mdi/js';
import { useI18n } from 'vue-i18n';
import { usePreferencesStore } from '@/stores/preferences.js';

const { t } = useI18n();
const preferences = usePreferencesStore();

const options = [
    { value: 'light', icon: mdiWeatherSunny },
    { value: 'dark', icon: mdiWeatherNight },
    { value: 'system', icon: mdiThemeLightDark },
];
</script>

<template>
    <v-btn-toggle
        :model-value="preferences.theme"
        mandatory
        density="compact"
        variant="outlined"
        divided
        rounded="lg"
        class="theme-switch"
        role="radiogroup"
        :aria-label="t('theme.label')"
        @update:model-value="preferences.setTheme"
    >
        <v-btn
            v-for="option in options"
            :key="option.value"
            v-tooltip:bottom="t(`theme.${option.value}`)"
            :value="option.value"
            :icon="option.icon"
            size="small"
            role="radio"
            :aria-checked="preferences.theme === option.value"
            :aria-label="t(`theme.${option.value}`)"
        />
    </v-btn-toggle>
</template>

<style scoped>
.theme-switch {
    height: 32px;
}

.theme-switch :deep(.v-btn) {
    min-width: 36px;
}
</style>
