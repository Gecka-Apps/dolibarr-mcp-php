<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { watchEffect } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useLocale, useTheme } from 'vuetify';
import { usePreferencesStore } from '@/stores/preferences.js';
import { useNotificationsStore } from '@/stores/notifications.js';
import AppShell from '@/layouts/AppShell.vue';
import GuestLayout from '@/layouts/GuestLayout.vue';

const route = useRoute();
const { t, locale } = useI18n();
const theme = useTheme();
const vuetifyLocale = useLocale();
const preferences = usePreferencesStore();
const notifications = useNotificationsStore();

watchEffect(() => {
    theme.change(preferences.theme);
});

watchEffect(() => {
    locale.value = preferences.locale;
    vuetifyLocale.current.value = preferences.locale;
    document.documentElement.lang = preferences.locale;
});

watchEffect(() => {
    const page = route.meta.title ? t(route.meta.title) : null;
    document.title = page ? `${page} | ${t('app.name')}` : t('app.name');
});
</script>

<template>
    <v-app>
        <!-- Nothing is rendered until the first navigation has passed the guard. -->
        <GuestLayout v-if="route.meta.layout === 'guest'" />
        <AppShell v-else-if="route.meta.layout === 'shell'" />
        <v-snackbar-queue
            v-model="notifications.queue"
            location="bottom end"
            closable
            :close-text="t('common.close')"
        />
    </v-app>
</template>
