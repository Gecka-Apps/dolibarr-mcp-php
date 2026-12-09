<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { blockedReason } from '@/utils/permissions.js';
import { displayName } from '@/utils/format.js';

const props = defineProps({
    user: { type: Object, required: true },
    permission: { type: Object, required: true },
    dbConfigured: { type: Boolean, required: true },
    saving: { type: Boolean, default: false },
    showLabel: { type: Boolean, default: false },
});

const emit = defineEmits(['change']);
const { t } = useI18n();

const reason = computed(() => blockedReason(props.permission, props.user, props.dbConfigured));
const label = computed(() => t(`permissions.${props.permission.field}.label`));
const accessibleLabel = computed(() =>
    t('users.switchLabel', { permission: label.value, name: displayName(props.user) }),
);
</script>

<template>
    <v-tooltip :disabled="!reason" :text="reason ? t(reason) : ''" location="top">
        <template #activator="{ props: tooltip }">
            <span v-bind="tooltip" class="permission-switch" :class="{ 'is-labelled': showLabel }">
                <v-switch
                    :model-value="Boolean(user[permission.field])"
                    :disabled="Boolean(reason)"
                    :readonly="saving"
                    :loading="saving ? 'primary' : false"
                    :label="showLabel ? label : undefined"
                    :aria-label="accessibleLabel"
                    :data-permission="permission.field"
                    @update:model-value="(value) => emit('change', Boolean(value))"
                />
            </span>
        </template>
    </v-tooltip>
</template>

<style scoped>
.permission-switch {
    display: inline-flex;
    justify-content: center;
}

.permission-switch.is-labelled {
    display: flex;
    justify-content: flex-start;
}
</style>
