// SPDX-License-Identifier: AGPL-3.0-or-later

import { createMemoryHistory } from 'vue-router';
import { api, ApiError, createApiClient } from '@/api/client.js';
import { useSessionStore } from '@/stores/session.js';
import { freshPinia, stubBrowserApis, user } from '@/test/utils.js';
import { safeRedirect, sessionGuard } from './guards.js';
import { createAppRouter } from './index.js';

// The router tests never render a page: blank views keep each navigation
// from compiling a real one.
vi.mock('@/views/InstallView.vue', () => ({ default: { render: () => null } }));
vi.mock('@/views/LoginView.vue', () => ({ default: { render: () => null } }));
vi.mock('@/views/UnavailableView.vue', () => ({ default: { render: () => null } }));
vi.mock('@/views/UsersView.vue', () => ({ default: { render: () => null } }));
vi.mock('@/views/SettingsView.vue', () => ({ default: { render: () => null } }));
vi.mock('@/views/AccountView.vue', () => ({ default: { render: () => null } }));

function route(name, { meta = {}, fullPath = `/${name}` } = {}) {
    return { name, meta, fullPath };
}

const admin = { admin: true };
const guest = { guest: true };

// Resolves once the router has completed a navigation to the named route.
function navigationTo(router, name) {
    return new Promise((resolve) => {
        const stop = router.afterEach((to) => {
            if (to.name === name) {
                stop();
                resolve();
            }
        });
    });
}

function loaded({ installed = true, currentUser = null } = {}) {
    const session = useSessionStore();
    session.loaded = true;
    session.installed = installed;
    session.user = currentUser;

    return session;
}

describe('sessionGuard', () => {
    beforeEach(() => {
        freshPinia();
        vi.restoreAllMocks();
    });

    it('sends everything to /install while not installed', async () => {
        loaded({ installed: false });

        expect(await sessionGuard(route('users', { meta: admin }))).toEqual({ name: 'install' });
        expect(await sessionGuard(route('login', { meta: guest }))).toEqual({ name: 'install' });
        expect(await sessionGuard(route('install'))).toBe(true);
    });

    it('closes /install once installed', async () => {
        loaded();
        expect(await sessionGuard(route('install'))).toEqual({ name: 'login' });

        loaded({ currentUser: user() });
        expect(await sessionGuard(route('install'))).toEqual({ name: 'users' });
    });

    it('sends signed-out visitors to /login with a redirect', async () => {
        loaded();

        expect(await sessionGuard(route('settings', { meta: admin }))).toEqual({
            name: 'login',
            query: { redirect: '/settings' },
        });
        expect(await sessionGuard(route('home', { fullPath: '/' }))).toEqual({ name: 'login' });
        expect(await sessionGuard(route('login', { meta: guest }))).toBe(true);
    });

    it('keeps non-administrators out of admin pages', async () => {
        loaded({ currentUser: user({ is_admin: false }) });

        expect(await sessionGuard(route('users', { meta: admin }))).toEqual({ name: 'account' });
        expect(await sessionGuard(route('account'))).toBe(true);
        expect(await sessionGuard(route('home'))).toEqual({ name: 'account' });
    });

    it('sends signed-in users away from the login page', async () => {
        loaded({ currentUser: user() });

        expect(await sessionGuard(route('login', { meta: guest }))).toEqual({ name: 'users' });
        expect(await sessionGuard(route('home'))).toEqual({ name: 'users' });
        expect(await sessionGuard(route('settings', { meta: admin }))).toBe(true);
    });

    it('shows the unavailable page when the status cannot be read', async () => {
        vi.spyOn(api, 'get').mockRejectedValue(new ApiError(0, 'Failed to fetch'));

        expect(await sessionGuard(route('users', { meta: admin }))).toEqual({
            name: 'unavailable',
            query: { redirect: '/users' },
        });
        expect(await sessionGuard(route('unavailable'))).toBe(true);
    });

    it('accepts only same-origin redirects', () => {
        expect(safeRedirect('/settings')).toBe('/settings');
        expect(safeRedirect('/oauth/authorize?client_id=a&state=b')).toBe(
            '/oauth/authorize?client_id=a&state=b',
        );
        expect(safeRedirect('//evil.example')).toBeNull();
        expect(safeRedirect('/\\evil.example')).toBeNull();
        expect(safeRedirect('/\t/evil.example')).toBeNull();
        expect(safeRedirect('https://evil.example')).toBeNull();
        expect(safeRedirect('javascript:alert(1)')).toBeNull();
        expect(safeRedirect(undefined)).toBeNull();
    });
});

describe('app router', () => {
    beforeEach(() => {
        stubBrowserApis();
        freshPinia();
        vi.restoreAllMocks();
    });

    it('lands an administrator on the access page', async () => {
        loaded({ currentUser: user() });
        const router = createAppRouter(createMemoryHistory());

        await router.push('/');

        expect(router.currentRoute.value.name).toBe('users');
    });

    it('has no page for the OAuth authorization endpoint', () => {
        const router = createAppRouter(createMemoryHistory());

        expect(router.resolve('/oauth/authorize?client_id=abc').name).toBeUndefined();
        expect(router.resolve('/settings').name).toBe('settings');
    });

    it('returns to /login with a redirect when a request answers 401', async () => {
        const session = loaded({ currentUser: user() });
        const router = createAppRouter(createMemoryHistory());
        await router.push('/settings');

        const client = createApiClient({
            fetch: async () => new Response('{}', { status: 401 }),
            baseUrl: 'http://localhost/api/',
        });
        const signedOut = navigationTo(router, 'login');
        await client.get('users').catch(() => {});
        await signedOut;

        expect(router.currentRoute.value.name).toBe('login');

        expect(session.user).toBeNull();
        expect(router.currentRoute.value.query.redirect).toBe('/settings');
    });
});
