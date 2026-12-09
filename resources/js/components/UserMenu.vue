<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { mdiAccountCircleOutline, mdiLogout } from '@mdi/js';
import { useSessionStore } from '@/stores/session.js';
import { useNotificationsStore } from '@/stores/notifications.js';
import { describeError } from '@/utils/errors.js';
import { displayName } from '@/utils/format.js';

const { t } = useI18n();
const router = useRouter();
const session = useSessionStore();
const notifications = useNotificationsStore();
const signingOut = ref(false);

const name = computed(() => displayName(session.user));
const initials = computed(() =>
    name.value
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0].toUpperCase())
        .join(''),
);

async function signOut() {
    signingOut.value = true;
    try {
        await session.logout();
        notifications.notify(t('login.signedOut'), 'info');
        await router.push({ name: 'login' });
    } catch (error) {
        notifications.notifyError(describeError(error));
    } finally {
        signingOut.value = false;
    }
}
</script>

<template>
    <v-menu location="bottom end" offset="6">
        <template #activator="{ props }">
            <v-btn v-bind="props" icon variant="text" :aria-label="t('nav.userMenu')">
                <v-avatar color="primary" variant="tonal" size="34">
                    <span class="text-body-medium font-weight-semibold">{{ initials }}</span>
                </v-avatar>
            </v-btn>
        </template>
        <v-list density="compact" min-width="240">
            <v-list-item :title="name" :subtitle="session.user?.login" />
            <v-divider class="my-1" />
            <v-list-item
                :to="{ name: 'account' }"
                :prepend-icon="mdiAccountCircleOutline"
                :title="t('nav.account')"
            />
            <v-list-item
                :prepend-icon="mdiLogout"
                :title="t('nav.signOut')"
                :disabled="signingOut"
                @click="signOut"
            />
        </v-list>
    </v-menu>
</template>
