<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mdiEyeOffOutline, mdiEyeOutline, mdiKeyOutline } from '@mdi/js';

defineOptions({ inheritAttrs: false });

const model = defineModel({ type: String, default: '' });
const { t } = useI18n();
const visible = ref(false);
</script>

<template>
    <v-text-field
        v-model="model"
        v-bind="$attrs"
        :type="visible ? 'text' : 'password'"
        :prepend-inner-icon="mdiKeyOutline"
        autocomplete="off"
        autocapitalize="off"
        spellcheck="false"
        class="api-key-field"
    >
        <template #append-inner>
            <v-btn
                :icon="visible ? mdiEyeOffOutline : mdiEyeOutline"
                :aria-label="visible ? t('apiKeyHelp.hide') : t('apiKeyHelp.show')"
                :aria-pressed="visible"
                variant="text"
                size="small"
                density="comfortable"
                @click="visible = !visible"
            />
        </template>
    </v-text-field>
</template>

<style scoped>
.api-key-field :deep(input) {
    font-family: var(--app-mono);
    letter-spacing: 0.02em;
}
</style>
