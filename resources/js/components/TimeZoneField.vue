<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mdiMapClockOutline } from '@mdi/js';
import { browserTimeZone, fetchTimeZones, matchTimeZone } from '@/utils/timezones.js';

defineOptions({ inheritAttrs: false });

const props = defineProps({
    // Fill an empty field with the zone of the browser once the list is loaded.
    prefill: { type: Boolean, default: false },
});

const model = defineModel({ type: String, default: null });
const { t } = useI18n();
const zones = ref([]);
const loading = ref(true);

onMounted(async () => {
    try {
        zones.value = await fetchTimeZones();
    } catch {
        zones.value = [];
    } finally {
        loading.value = false;
    }

    if (props.prefill && !model.value) {
        model.value = matchTimeZone(zones.value, browserTimeZone()) || null;
    }
});
</script>

<template>
    <v-autocomplete
        v-model="model"
        v-bind="$attrs"
        :items="zones"
        :loading="loading"
        :label="t('timezone.label')"
        :hint="t('timezone.hint')"
        persistent-hint
        :prepend-inner-icon="mdiMapClockOutline"
        auto-select-first
        autocomplete="off"
        spellcheck="false"
    />
</template>
