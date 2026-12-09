// SPDX-License-Identifier: AGPL-3.0-or-later

import { createRouter, createWebHistory } from 'vue-router';
import { setApiHandlers } from '@/api/client.js';
import { useSessionStore } from '@/stores/session.js';
import { useNotificationsStore } from '@/stores/notifications.js';
import { t } from '@/i18n/index.js';
import { sessionGuard } from './guards.js';

// `meta.layout` picks the frame App.vue renders around the page: 'guest' for
// the signed-out pages, 'shell' for the navigation layout.
export const routes = [
    {
        path: '/install',
        name: 'install',
        component: () => import('@/views/InstallView.vue'),
        meta: { layout: 'guest', title: 'install.title' },
    },
    {
        path: '/login',
        name: 'login',
        component: () => import('@/views/LoginView.vue'),
        meta: { layout: 'guest', guest: true, title: 'login.title' },
    },
    {
        path: '/unavailable',
        name: 'unavailable',
        component: () => import('@/views/UnavailableView.vue'),
        meta: { layout: 'guest', title: 'unavailable.title' },
    },
    // Never rendered: the guard sends each user to their home page.
    { path: '/', name: 'home', component: { render: () => null }, meta: { layout: 'shell' } },
    {
        path: '/users',
        name: 'users',
        component: () => import('@/views/UsersView.vue'),
        meta: { layout: 'shell', admin: true, title: 'users.title' },
    },
    {
        path: '/settings',
        name: 'settings',
        component: () => import('@/views/SettingsView.vue'),
        meta: { layout: 'shell', admin: true, title: 'settings.title' },
    },
    {
        path: '/tools',
        name: 'tools',
        component: () => import('@/views/ToolsView.vue'),
        meta: { layout: 'shell', title: 'tools.title' },
    },
    {
        path: '/account',
        name: 'account',
        component: () => import('@/views/AccountView.vue'),
        meta: { layout: 'shell', title: 'account.title' },
    },
    { path: '/:pathMatch(.*)*', redirect: '/' },
];

/**
 * Sends the visitor to the login page when a request answers 401, and to the
 * install page when the server reports it is not installed.
 */
export function bindApiToRouter(router) {
    setApiHandlers({
        onUnauthorized() {
            const session = useSessionStore();
            const current = router.currentRoute.value;
            const wasSignedIn = session.user !== null;
            session.markSignedOut();
            if (current.meta.guest || current.name === 'install') {
                return;
            }
            if (wasSignedIn) {
                useNotificationsStore().notify(t('login.sessionEnded'), 'info');
            }
            router.push({ name: 'login', query: { redirect: current.fullPath } });
        },
        onNotInstalled() {
            useSessionStore().markNotInstalled();
            router.push({ name: 'install' });
        },
    });
}

export function createAppRouter(history = createWebHistory()) {
    const router = createRouter({
        history,
        routes,
        scrollBehavior: () => ({ top: 0 }),
    });
    router.beforeEach(sessionGuard);
    bindApiToRouter(router);

    return router;
}
