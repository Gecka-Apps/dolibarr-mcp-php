// SPDX-License-Identifier: AGPL-3.0-or-later

import { useSessionStore } from '@/stores/session.js';

export function homeFor(user) {
    return user?.is_admin ? { name: 'users' } : { name: 'account' };
}

/**
 * Keeps a path from the redirect query only when it stays on this origin.
 * The value goes through the URL parser, as the browser would read it, so
 * forms such as `/\host` cannot lead to another site.
 */
export function safeRedirect(value) {
    if (typeof value !== 'string' || !value.startsWith('/') || value.startsWith('//')) {
        return null;
    }

    const { origin } = window.location;
    let url;
    try {
        url = new URL(value, origin);
    } catch {
        return null;
    }

    return url.origin === origin ? url.pathname + url.search + url.hash : null;
}

function loginWithRedirect(to) {
    return to.name === 'home'
        ? { name: 'login' }
        : { name: 'login', query: { redirect: to.fullPath } };
}

/**
 * Global guard: the install state comes first, then the session, then the
 * administrator flag. Route meta: `guest` for pages reserved to signed-out
 * visitors, `admin` for administrator pages.
 */
export async function sessionGuard(to) {
    const session = useSessionStore();
    await session.ensureLoaded();

    if (!session.loaded) {
        return to.name === 'unavailable'
            ? true
            : { name: 'unavailable', query: { redirect: to.fullPath } };
    }
    if (to.name === 'unavailable') {
        return session.user ? homeFor(session.user) : { name: 'login' };
    }

    if (!session.installed) {
        return to.name === 'install' ? true : { name: 'install' };
    }
    if (to.name === 'install') {
        return session.user ? homeFor(session.user) : { name: 'login' };
    }

    if (!session.user) {
        return to.meta.guest ? true : loginWithRedirect(to);
    }
    if (to.meta.guest || to.name === 'home') {
        return homeFor(session.user);
    }
    if (to.meta.admin && !session.isAdmin) {
        return { name: 'account' };
    }

    return true;
}
