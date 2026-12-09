// SPDX-License-Identifier: AGPL-3.0-or-later

import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { i18n } from '@/i18n/index.js';
import { createAppVuetify } from '@/plugins/vuetify.js';

/**
 * jsdom lacks the layout and media APIs Vuetify relies on.
 */
export function stubBrowserApis() {
    globalThis.ResizeObserver ??= class {
        observe() {}
        unobserve() {}
        disconnect() {}
    };
    globalThis.IntersectionObserver ??= class {
        observe() {}
        unobserve() {}
        disconnect() {}
    };
    window.scrollTo = () => {};
    window.matchMedia ??= (query) => ({
        matches: false,
        media: query,
        addEventListener() {},
        removeEventListener() {},
        addListener() {},
        removeListener() {},
    });
}

export function freshPinia() {
    const pinia = createPinia();
    setActivePinia(pinia);

    return pinia;
}

export function testRouter() {
    const blank = { render: () => null };

    return createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: '/', name: 'home', component: blank },
            { path: '/users', name: 'users', component: blank },
            { path: '/settings', name: 'settings', component: blank },
            { path: '/account', name: 'account', component: blank },
            { path: '/login', name: 'login', component: blank },
        ],
    });
}

/**
 * Global mounting options with the real Vuetify, i18n (English) and the given
 * Pinia instance.
 */
export function plugins(pinia, router = testRouter()) {
    i18n.global.locale.value = 'en';

    return { plugins: [pinia, i18n, createAppVuetify({ theme: 'light', locale: 'en' }), router] };
}

export function user(overrides = {}) {
    return {
        id: 1,
        dolibarr_id: 10,
        login: 'admin',
        name: 'Ada Admin',
        email: 'ada@example.com',
        is_admin: true,
        can_use: true,
        can_write: true,
        can_delete: false,
        can_sql: false,
        can_accounting: false,
        has_api_key: true,
        last_seen_at: null,
        ...overrides,
    };
}

export function deferred() {
    let resolve;
    let reject;
    const promise = new Promise((res, rej) => {
        resolve = res;
        reject = rej;
    });

    return { promise, resolve, reject };
}
