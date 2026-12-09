<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import AppBrand from '@/components/AppBrand.vue';
import LocaleSwitch from '@/components/LocaleSwitch.vue';
import ThemeSwitch from '@/components/ThemeSwitch.vue';
</script>

<template>
    <v-main class="guest">
        <header class="guest__bar">
            <AppBrand tagline />
            <div class="guest__tools">
                <LocaleSwitch />
                <ThemeSwitch />
            </div>
        </header>
        <div class="guest__body">
            <router-view />
        </div>
    </v-main>
</template>

<style scoped>
.guest {
    min-height: 100vh;
    display: flex;
    flex-direction: column;
}

.guest__bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    padding: 1.25rem 1.5rem;
}

.guest__tools {
    display: flex;
    align-items: center;
    gap: 0.5rem;
}

.guest__body {
    flex: 1;
    display: flex;
    justify-content: center;
    align-items: flex-start;
    padding: 4vh 1rem 3rem;
}

@media (max-width: 599.98px) {
    .guest__bar {
        padding: 1rem;
    }

    .guest__body {
        padding-top: 1rem;
    }
}
</style>
