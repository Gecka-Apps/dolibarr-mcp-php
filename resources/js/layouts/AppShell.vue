<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useDisplay } from 'vuetify';
import {
    mdiAccountCircleOutline,
    mdiShieldAccountOutline,
    mdiToolboxOutline,
    mdiTuneVariant,
} from '@mdi/js';
import { useSessionStore } from '@/stores/session.js';
import AppBrand from '@/components/AppBrand.vue';
import LocaleSwitch from '@/components/LocaleSwitch.vue';
import ThemeSwitch from '@/components/ThemeSwitch.vue';
import UserMenu from '@/components/UserMenu.vue';

const { t } = useI18n();
const { mdAndUp } = useDisplay();
const session = useSessionStore();

const items = computed(() => {
    const tools = { name: 'tools', icon: mdiToolboxOutline, label: 'nav.tools' };
    const account = { name: 'account', icon: mdiAccountCircleOutline, label: 'nav.account' };
    if (!session.isAdmin) {
        return [tools, account];
    }

    return [
        { name: 'users', icon: mdiShieldAccountOutline, label: 'nav.users' },
        { name: 'settings', icon: mdiTuneVariant, label: 'nav.settings' },
        tools,
        account,
    ];
});

// A single destination needs no navigation of its own: the user menu reaches it.
const hasNavigation = computed(() => items.value.length > 1);
</script>

<template>
    <v-app-bar flat border="b" density="comfortable" color="surface">
        <div class="shell-bar">
            <AppBrand />
            <div class="shell-bar__tools">
                <LocaleSwitch />
                <ThemeSwitch />
                <UserMenu />
            </div>
        </div>
    </v-app-bar>

    <v-navigation-drawer
        v-if="hasNavigation && mdAndUp"
        permanent
        width="232"
        color="background"
        border="0"
    >
        <nav :aria-label="t('nav.main')">
            <v-list nav density="comfortable" color="primary" class="pt-4 px-3">
                <v-list-item
                    v-for="item in items"
                    :key="item.name"
                    :to="{ name: item.name }"
                    :prepend-icon="item.icon"
                    :title="t(item.label)"
                    rounded="lg"
                />
            </v-list>
        </nav>
    </v-navigation-drawer>

    <v-main>
        <router-view />
    </v-main>

    <v-bottom-navigation
        v-if="hasNavigation && !mdAndUp"
        grow
        color="primary"
        border="t"
        elevation="0"
        :aria-label="t('nav.main')"
    >
        <v-btn v-for="item in items" :key="item.name" :to="{ name: item.name }">
            <v-icon :icon="item.icon" />
            <span class="shell-nav-label">{{ t(item.label) }}</span>
        </v-btn>
    </v-bottom-navigation>
</template>

<style scoped>
.shell-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    width: 100%;
    padding-inline: 1.25rem 0.75rem;
}

.shell-nav-label {
    white-space: nowrap;
}

.shell-bar__tools {
    display: flex;
    align-items: center;
    gap: 0.375rem;
}

@media (max-width: 599.98px) {
    .shell-bar {
        padding-inline: 1rem 0.25rem;
    }

    .shell-bar :deep(.app-brand__name) {
        display: none;
    }
}
</style>
