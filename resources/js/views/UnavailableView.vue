<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { mdiCloudOffOutline } from '@mdi/js';
import { safeRedirect } from '@/router/guards.js';

const { t } = useI18n();
const route = useRoute();
const router = useRouter();
const retrying = ref(false);

async function retry() {
    retrying.value = true;
    try {
        await router.replace(safeRedirect(route.query.redirect) ?? '/');
    } finally {
        retrying.value = false;
    }
}
</script>

<template>
    <div class="app-guest-panel">
        <v-card class="pa-6 pa-sm-8" border flat>
            <v-icon :icon="mdiCloudOffOutline" size="32" color="warning" class="mb-3" />
            <h1 class="text-headline-small font-weight-semibold mb-2">
                {{ t('unavailable.title') }}
            </h1>
            <p class="app-muted mb-6">{{ t('unavailable.body') }}</p>
            <v-btn color="primary" flat :loading="retrying" @click="retry">
                {{ t('common.retry') }}
            </v-btn>
        </v-card>
    </div>
</template>
