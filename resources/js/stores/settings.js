// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import { api } from '@/api/client.js';

export const SSL_MODES = ['disabled', 'required', 'verify_ca', 'verify_identity'];

export const useSettingsStore = defineStore('settings', () => {
    const settings = ref(null);
    const loading = ref(false);

    const dbConfigured = computed(() => Boolean(settings.value?.db_configured));

    async function fetchSettings() {
        loading.value = true;
        try {
            const { data } = await api.get('settings');
            settings.value = data;
        } finally {
            loading.value = false;
        }
    }

    async function save(payload) {
        const { data } = await api.put('settings', { json: payload });
        settings.value = data;

        return data;
    }

    function removeDatabase() {
        return save({
            dolibarr_url: settings.value?.dolibarr_url ?? '',
            timezone: settings.value?.timezone ?? null,
            db: null,
        });
    }

    function testDatabase() {
        return api.post('settings/test-db');
    }

    return { settings, loading, dbConfigured, fetchSettings, save, removeDatabase, testDatabase };
});
