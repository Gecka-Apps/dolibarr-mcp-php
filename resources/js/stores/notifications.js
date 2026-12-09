// SPDX-License-Identifier: AGPL-3.0-or-later

import { ref } from 'vue';
import { defineStore } from 'pinia';

// Feeds the VSnackbarQueue mounted in App.vue, which removes each message
// from the array once it is shown.
export const useNotificationsStore = defineStore('notifications', () => {
    const queue = ref([]);

    function notify(text, color = 'success') {
        queue.value.push({ text, color, timeout: color === 'error' ? 8000 : 4000 });
    }

    function notifyError(text) {
        notify(text, 'error');
    }

    return { queue, notify, notifyError };
});
