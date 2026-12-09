<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { mdiCheck, mdiTranslate } from '@mdi/js';
import { useI18n } from 'vue-i18n';
import { usePreferencesStore } from '@/stores/preferences.js';
import { LOCALES } from '@/utils/preferences.js';

const { t } = useI18n();
const preferences = usePreferencesStore();
</script>

<template>
    <v-menu location="bottom end">
        <template #activator="{ props }">
            <v-btn
                v-bind="props"
                variant="text"
                size="small"
                :prepend-icon="mdiTranslate"
                :aria-label="t('locale.label')"
            >
                {{ preferences.locale.toUpperCase() }}
            </v-btn>
        </template>
        <v-list density="compact" min-width="160" :aria-label="t('locale.label')">
            <v-list-item
                v-for="code in LOCALES"
                :key="code"
                :lang="code"
                :title="t(`locale.${code}`)"
                :active="preferences.locale === code"
                @click="preferences.setLocale(code)"
            >
                <template #append>
                    <v-icon v-if="preferences.locale === code" :icon="mdiCheck" size="small" />
                </template>
            </v-list-item>
        </v-list>
    </v-menu>
</template>
