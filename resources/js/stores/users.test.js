// SPDX-License-Identifier: AGPL-3.0-or-later

import { api, ApiError } from '@/api/client.js';
import { deferred, freshPinia, user } from '@/test/utils.js';
import { useUsersStore } from './users.js';

describe('users store', () => {
    let store;

    beforeEach(() => {
        freshPinia();
        vi.restoreAllMocks();
        store = useUsersStore();
        store.users = [user({ id: 1, can_write: false }), user({ id: 2, login: 'bob' })];
    });

    it('sorts users by login', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({
            data: [user({ id: 2, login: 'zoe' }), user({ id: 3, login: 'anna' })],
        });

        await store.fetchUsers();

        expect(store.users.map((u) => u.login)).toEqual(['anna', 'zoe']);
        expect(store.loaded).toBe(true);
    });

    it('applies a permission before the server answers', async () => {
        const request = deferred();
        const patch = vi.spyOn(api, 'patch').mockReturnValue(request.promise);

        const saving = store.setPermission(1, 'can_write', true);

        expect(store.users[0].can_write).toBe(true);
        expect(store.isSaving(1, 'can_write')).toBe(true);
        expect(patch).toHaveBeenCalledWith('users/1', { json: { can_write: true } });

        request.resolve({ data: user({ id: 1, can_write: true, has_api_key: false }) });
        await saving;

        expect(store.users[0].can_write).toBe(true);
        expect(store.users[0].has_api_key).toBe(false);
        expect(store.isSaving(1, 'can_write')).toBe(false);
    });

    it('rolls back when the server refuses', async () => {
        vi.spyOn(api, 'patch').mockRejectedValue(new ApiError(500, 'Server Error'));

        await expect(store.setPermission(1, 'can_write', true)).rejects.toMatchObject({
            status: 500,
        });

        expect(store.users[0].can_write).toBe(false);
        expect(store.isSaving(1, 'can_write')).toBe(false);
    });

    it('keeps another field that is still being saved when merging the answer', async () => {
        const first = deferred();
        const second = deferred();
        vi.spyOn(api, 'patch')
            .mockReturnValueOnce(first.promise)
            .mockReturnValueOnce(second.promise);

        const writing = store.setPermission(1, 'can_write', true);
        const sql = store.setPermission(1, 'can_sql', true);

        first.resolve({ data: user({ id: 1, can_write: true, can_sql: false }) });
        await writing;
        expect(store.users[0].can_sql).toBe(true);

        second.resolve({ data: user({ id: 1, can_write: true, can_sql: true }) });
        await sql;
        expect(store.users[0]).toMatchObject({ can_write: true, can_sql: true });
    });

    it('lists only unregistered Dolibarr users as candidates', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({
            data: [
                { dolibarr_id: 10, login: 'admin', registered: true, active: true },
                { dolibarr_id: 11, login: 'carol', registered: false, active: true },
            ],
        });

        await store.fetchCandidates();

        expect(store.candidates.map((c) => c.login)).toEqual(['carol']);
    });

    it('adds a user and drops it from the candidates', async () => {
        store.candidates = [{ dolibarr_id: 11, login: 'carol', registered: false, active: true }];
        const post = vi
            .spyOn(api, 'post')
            .mockResolvedValue({ data: user({ id: 3, dolibarr_id: 11, login: 'carol' }) });

        await store.addUser(11);

        expect(post).toHaveBeenCalledWith('users', { json: { dolibarr_id: 11 } });
        expect(store.users.map((u) => u.login)).toEqual(['admin', 'bob', 'carol']);
        expect(store.candidates).toEqual([]);
    });

    it('removes a user', async () => {
        const del = vi.spyOn(api, 'delete').mockResolvedValue(null);

        await store.removeUser(2);

        expect(del).toHaveBeenCalledWith('users/2');
        expect(store.users.map((u) => u.id)).toEqual([1]);
    });
});
