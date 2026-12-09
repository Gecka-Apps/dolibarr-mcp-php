// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import { api } from '@/api/client.js';

export const useSessionStore = defineStore('session', () => {
    const loaded = ref(false);
    const loadError = ref(null);
    const installed = ref(false);
    const user = ref(null);

    const isAuthenticated = computed(() => user.value !== null);
    const isAdmin = computed(() => Boolean(user.value?.is_admin));

    let loading = null;

    /**
     * Resolves to the current user, or null when the session is missing or
     * no longer grants access.
     */
    async function fetchMe() {
        try {
            const { data } = await api.get('auth/me', { quiet: [401, 403] });
            return data;
        } catch (error) {
            if (error.status === 401 || error.status === 403) {
                return null;
            }
            throw error;
        }
    }

    async function load() {
        loadError.value = null;
        try {
            const status = await api.get('status');
            installed.value = Boolean(status.installed);
            user.value = status.installed && status.authenticated ? await fetchMe() : null;
            loaded.value = true;
        } catch (error) {
            loadError.value = error;
        }
    }

    /**
     * Loads the install state and the signed-in user once. A failed load
     * leaves `loaded` false and `loadError` set, and the next call retries.
     */
    function ensureLoaded() {
        if (loaded.value) {
            return Promise.resolve();
        }
        loading ??= load().finally(() => {
            loading = null;
        });

        return loading;
    }

    async function install(payload) {
        await api.post('install', { json: payload, quiet: [409] });
        installed.value = true;
        user.value = await fetchMe();
    }

    async function login(apiKey) {
        const { data } = await api.post('auth/login', { json: { api_key: apiKey } });
        installed.value = true;
        user.value = data;
    }

    async function refreshUser() {
        user.value = await fetchMe();
    }

    async function logout() {
        try {
            await api.post('auth/logout', { quiet: [401] });
        } catch (error) {
            if (error.status !== 401) {
                throw error;
            }
        }
        user.value = null;
    }

    function markSignedOut() {
        user.value = null;
    }

    function markNotInstalled() {
        installed.value = false;
        user.value = null;
    }

    function markInstalled() {
        installed.value = true;
    }

    return {
        loaded,
        loadError,
        installed,
        user,
        isAuthenticated,
        isAdmin,
        ensureLoaded,
        fetchMe,
        install,
        login,
        refreshUser,
        logout,
        markSignedOut,
        markNotInstalled,
        markInstalled,
    };
});
