<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mdiCheck, mdiContentCopy } from '@mdi/js';
import { useNotificationsStore } from '@/stores/notifications.js';

const { t } = useI18n();
const notifications = useNotificationsStore();

const endpoint = `${window.location.origin}/mcp`;
const copied = ref(false);
const field = ref(null);
let resetTimer = null;

async function copy() {
    try {
        // navigator.clipboard only exists in secure contexts (HTTPS or localhost).
        await navigator.clipboard.writeText(endpoint);
        copied.value = true;
        notifications.notify(t('settings.connect.copied'));
        clearTimeout(resetTimer);
        resetTimer = setTimeout(() => (copied.value = false), 2000);
    } catch {
        notifications.notifyError(t('settings.connect.copyFailed'));
        const selection = window.getSelection();
        const range = document.createRange();
        range.selectNodeContents(field.value);
        selection.removeAllRanges();
        selection.addRange(range);
    }
}
</script>

<template>
    <section class="connect" aria-labelledby="connect-title">
        <h2 id="connect-title" class="app-section-title">{{ t('settings.connect.title') }}</h2>
        <p class="connect__label">{{ t('settings.connect.endpoint') }}</p>
        <div class="connect__endpoint">
            <code ref="field" class="connect__url" data-test="endpoint">{{ endpoint }}</code>
            <v-btn
                v-tooltip:top="t('settings.connect.copy')"
                :icon="copied ? mdiCheck : mdiContentCopy"
                variant="text"
                size="small"
                :aria-label="t('settings.connect.copy')"
                @click="copy"
            />
        </div>
        <p class="connect__body">{{ t('settings.connect.body') }}</p>
    </section>
</template>

<style scoped>
.connect {
    padding: 1.25rem 1.25rem 1.375rem;
    border-radius: 12px;
    background: rgb(var(--v-theme-primary));
    color: rgb(var(--v-theme-on-primary));
}

.connect__label {
    margin-top: 1rem;
    font-size: 0.8125rem;
    opacity: 0.85;
}

.connect__endpoint {
    display: flex;
    align-items: center;
    gap: 0.25rem;
    margin-top: 0.375rem;
    padding: 0.375rem 0.25rem 0.375rem 0.75rem;
    border-radius: 8px;
    background: rgba(var(--v-theme-on-primary), 0.12);
}

.connect__url {
    flex: 1;
    min-width: 0;
    font-family: var(--app-mono);
    font-size: 0.9375rem;
    overflow-wrap: anywhere;
    user-select: all;
}

.connect__body {
    margin-top: 0.875rem;
    font-size: 0.875rem;
    line-height: 1.55;
    opacity: 0.92;
}
</style>
