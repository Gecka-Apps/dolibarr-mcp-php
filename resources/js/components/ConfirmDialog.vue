<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { useI18n } from 'vue-i18n';

defineProps({
    title: { type: String, required: true },
    text: { type: String, required: true },
    confirmLabel: { type: String, required: true },
    loading: { type: Boolean, default: false },
});

const emit = defineEmits(['confirm']);
const open = defineModel({ type: Boolean, default: false });
const { t } = useI18n();
</script>

<template>
    <v-dialog v-model="open" max-width="440" :persistent="loading">
        <v-card :title="title" class="pa-2">
            <v-card-text class="pt-2">{{ text }}</v-card-text>
            <v-card-actions>
                <v-spacer />
                <v-btn variant="text" :disabled="loading" @click="open = false">
                    {{ t('common.cancel') }}
                </v-btn>
                <v-btn color="error" variant="flat" :loading="loading" @click="emit('confirm')">
                    {{ confirmLabel }}
                </v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>
