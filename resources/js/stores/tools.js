// SPDX-License-Identifier: AGPL-3.0-or-later

import { ref } from 'vue';
import { defineStore } from 'pinia';
import { api } from '@/api/client.js';

export const useToolsStore = defineStore('tools', () => {
    const tools = ref([]);
    const loading = ref(false);
    const loaded = ref(false);

    async function fetchTools() {
        loading.value = true;
        try {
            const { data } = await api.get('tools');
            tools.value = data;
            loaded.value = true;
        } finally {
            loading.value = false;
        }
    }

    return { tools, loading, loaded, fetchTools };
});
