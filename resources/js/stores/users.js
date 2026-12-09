// SPDX-License-Identifier: AGPL-3.0-or-later

import { reactive, ref } from 'vue';
import { defineStore } from 'pinia';
import { api } from '@/api/client.js';

const byLogin = (a, b) => a.login.localeCompare(b.login);

export const useUsersStore = defineStore('users', () => {
    const users = ref([]);
    const loading = ref(false);
    const loaded = ref(false);
    const candidates = ref([]);

    // Number of PATCH requests in flight per "id:field".
    const saving = reactive({});

    const savingKey = (id, field) => `${id}:${field}`;
    const find = (id) => users.value.find((user) => user.id === id);

    function isSaving(id, field) {
        return (saving[savingKey(id, field)] ?? 0) > 0;
    }

    async function fetchUsers() {
        loading.value = true;
        try {
            const { data } = await api.get('users');
            users.value = [...data].sort(byLogin);
            loaded.value = true;
        } finally {
            loading.value = false;
        }
    }

    async function fetchCandidates() {
        const { data } = await api.get('dolibarr-users');
        candidates.value = data.filter((candidate) => !candidate.registered);

        return candidates.value;
    }

    async function addUser(dolibarrId) {
        const { data } = await api.post('users', { json: { dolibarr_id: dolibarrId } });
        users.value = [...users.value, data].sort(byLogin);
        candidates.value = candidates.value.filter((c) => c.dolibarr_id !== dolibarrId);

        return data;
    }

    /**
     * Applies a permission change immediately and saves it. On failure the
     * field goes back to its previous value, unless another change has
     * replaced it meanwhile. The server's answer is merged field by field,
     * skipping fields that still have their own request in flight.
     */
    async function setPermission(id, field, value) {
        const user = find(id);
        if (!user) {
            return;
        }

        const previous = user[field];
        const key = savingKey(id, field);
        user[field] = value;
        saving[key] = (saving[key] ?? 0) + 1;

        try {
            const { data } = await api.patch(`users/${id}`, { json: { [field]: value } });
            saving[key] -= 1;
            const current = find(id);
            if (current) {
                for (const [name, serverValue] of Object.entries(data)) {
                    if (!isSaving(id, name)) {
                        current[name] = serverValue;
                    }
                }
            }
        } catch (error) {
            saving[key] -= 1;
            const current = find(id);
            if (current && current[field] === value) {
                current[field] = previous;
            }
            throw error;
        }
    }

    async function removeUser(id) {
        await api.delete(`users/${id}`);
        users.value = users.value.filter((user) => user.id !== id);
    }

    return {
        users,
        loading,
        loaded,
        candidates,
        isSaving,
        fetchUsers,
        fetchCandidates,
        addUser,
        setPermission,
        removeUser,
    };
});
