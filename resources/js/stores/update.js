// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import { api } from '@/api/client.js';
import { navigation } from '@/utils/navigation.js';

export const RUNNING_PHASES = ['download', 'verify', 'extract', 'switch'];

// Kept on an object so tests can skip the waits.
export const pauses = {
    wait(milliseconds) {
        return new Promise((resolve) => setTimeout(resolve, milliseconds));
    },
};

// Statuses that end the steps at once: the session, the CSRF token or the
// permission is gone, or the server is not installed any more.
const FINAL_STATUSES = [401, 403, 409, 419];
const MAX_FAILURES = 5;
const RELOAD_ATTEMPTS = 60;

/**
 * Installed version, latest release, and the update the server runs in
 * steps. This page drives the steps of an update under way, whoever
 * started it, and reloads once the server answers with another version
 * than the one it was loaded with.
 */
export const useUpdateStore = defineStore('update', () => {
    const status = ref(null);
    const loading = ref(false);
    const checking = ref(false);
    const starting = ref(false);
    const driving = ref(false);
    const stalled = ref(null);
    const reloading = ref(null);
    let loadedVersion = null;

    const update = computed(() => status.value?.update ?? null);
    const running = computed(() => RUNNING_PHASES.includes(update.value?.phase));
    const canInstall = computed(
        () =>
            Boolean(status.value?.update_available) &&
            status.value.blockers.length === 0 &&
            !running.value &&
            reloading.value === null,
    );

    async function followNewVersion(version) {
        if (reloading.value !== null) {
            return;
        }
        reloading.value = version;

        // The first requests of the new release check its files and migrate
        // the database, and may answer 503 meanwhile.
        for (let attempt = 0; attempt < RELOAD_ATTEMPTS; attempt++) {
            try {
                const server = await api.get('status');
                if (server.version === version) {
                    break;
                }
            } catch {
                // Tried again below.
            }
            await pauses.wait(1000);
        }
        navigation.reload();
    }

    function apply(data) {
        status.value = data;
        loadedVersion ??= data.installed;
        if (data.installed !== loadedVersion) {
            followNewVersion(data.installed);
        }
    }

    async function drive() {
        if (driving.value) {
            return;
        }
        driving.value = true;
        stalled.value = null;
        let failures = 0;

        try {
            while (running.value && reloading.value === null) {
                let data;
                try {
                    ({ data } = await api.post('update/step'));
                    failures = 0;
                } catch (error) {
                    // A step cut by the host answers 5xx or nothing; the next
                    // one carries on from the recorded state.
                    if (FINAL_STATUSES.includes(error.status) || ++failures >= MAX_FAILURES) {
                        stalled.value = error;
                        return;
                    }
                    await pauses.wait(2000);
                    continue;
                }

                apply(data);
                if (update.value?.phase === 'done') {
                    await followNewVersion(update.value.version);
                    return;
                }
                if (update.value?.busy) {
                    await pauses.wait(1000);
                }
            }
        } finally {
            driving.value = false;
        }
    }

    async function load() {
        loading.value = true;
        try {
            const { data } = await api.get('update');
            apply(data);
        } finally {
            loading.value = false;
        }
        if (running.value) {
            drive();
        }
    }

    async function check() {
        checking.value = true;
        try {
            const { data } = await api.post('update/check');
            apply(data);
        } finally {
            checking.value = false;
        }
    }

    async function install() {
        starting.value = true;
        stalled.value = null;
        try {
            const { data } = await api.post('update');
            apply(data);
        } finally {
            starting.value = false;
        }
        await drive();
    }

    return {
        status,
        loading,
        checking,
        starting,
        driving,
        stalled,
        reloading,
        update,
        running,
        canInstall,
        load,
        check,
        install,
        drive,
    };
});
