// SPDX-License-Identifier: AGPL-3.0-or-later

import { api, ApiError } from '@/api/client.js';
import { freshPinia, user } from '@/test/utils.js';
import { useSessionStore } from './session.js';

describe('session store', () => {
    beforeEach(() => {
        freshPinia();
        vi.restoreAllMocks();
    });

    it('loads the status, then the signed-in user', async () => {
        const get = vi
            .spyOn(api, 'get')
            .mockImplementation(async (path) =>
                path === 'status' ? { installed: true, authenticated: true } : { data: user() },
            );
        const session = useSessionStore();

        await session.ensureLoaded();

        expect(get.mock.calls.map(([path]) => path)).toEqual(['status', 'auth/me']);
        expect(session.loaded).toBe(true);
        expect(session.installed).toBe(true);
        expect(session.isAdmin).toBe(true);
    });

    it('loads only once, even when called concurrently', async () => {
        const get = vi
            .spyOn(api, 'get')
            .mockResolvedValue({ installed: true, authenticated: false });
        const session = useSessionStore();

        await Promise.all([session.ensureLoaded(), session.ensureLoaded()]);
        await session.ensureLoaded();

        expect(get).toHaveBeenCalledTimes(1);
        expect(session.user).toBeNull();
    });

    it('skips /auth/me while the server is not installed', async () => {
        const get = vi
            .spyOn(api, 'get')
            .mockResolvedValue({ installed: false, authenticated: false });
        const session = useSessionStore();

        await session.ensureLoaded();

        expect(get).toHaveBeenCalledTimes(1);
        expect(session.installed).toBe(false);
    });

    it('treats a 401 from /auth/me as signed out, without the global handler', async () => {
        const get = vi.spyOn(api, 'get').mockImplementation(async (path) => {
            if (path === 'status') {
                return { installed: true, authenticated: true };
            }
            throw new ApiError(401, 'Unauthenticated.');
        });
        const session = useSessionStore();

        await session.ensureLoaded();

        expect(get).toHaveBeenLastCalledWith('auth/me', { quiet: [401, 403] });
        expect(session.loaded).toBe(true);
        expect(session.user).toBeNull();
    });

    it('keeps the error and retries on the next call when the status fails', async () => {
        const get = vi
            .spyOn(api, 'get')
            .mockRejectedValueOnce(new ApiError(0, 'Failed to fetch'))
            .mockResolvedValueOnce({ installed: true, authenticated: false });
        const session = useSessionStore();

        await session.ensureLoaded();
        expect(session.loaded).toBe(false);
        expect(session.loadError.status).toBe(0);

        await session.ensureLoaded();
        expect(session.loaded).toBe(true);
        expect(session.loadError).toBeNull();
        expect(get).toHaveBeenCalledTimes(2);
    });

    it('signs in with the API key', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: user({ is_admin: false }) });
        const session = useSessionStore();

        await session.login('secret');

        expect(post).toHaveBeenCalledWith('auth/login', { json: { api_key: 'secret' } });
        expect(session.isAuthenticated).toBe(true);
        expect(session.isAdmin).toBe(false);
    });

    it('signs out locally even when the session had already ended', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(401, 'Unauthenticated.'));
        const session = useSessionStore();
        session.user = user();

        await session.logout();

        expect(session.user).toBeNull();
    });

    it('fetches the user after installing', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: user() });
        vi.spyOn(api, 'get').mockResolvedValue({ data: user() });
        const session = useSessionStore();

        await session.install({ dolibarr_url: 'https://erp.example.com', api_key: 'k' });

        expect(post).toHaveBeenCalledWith('install', {
            json: { dolibarr_url: 'https://erp.example.com', api_key: 'k' },
            quiet: [409],
        });
        expect(session.installed).toBe(true);
        expect(session.user.login).toBe('admin');
    });
});
