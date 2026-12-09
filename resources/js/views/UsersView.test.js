// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils';
import { api, ApiError } from '@/api/client.js';
import { useSessionStore } from '@/stores/session.js';
import { useNotificationsStore } from '@/stores/notifications.js';
import { useUsersStore } from '@/stores/users.js';
import { deferred, freshPinia, plugins, stubBrowserApis, user } from '@/test/utils.js';
import UsersView from './UsersView.vue';

const self = user({ id: 1, login: 'admin', name: 'Ada Admin' });
const bob = user({
    id: 2,
    login: 'bob',
    name: 'Bob Martin',
    is_admin: false,
    can_use: true,
    can_write: false,
    has_api_key: false,
});
const carol = user({
    id: 3,
    login: 'carol',
    name: 'Carol Petit',
    is_admin: false,
    can_use: false,
    can_write: false,
});

function settingsResponse(dbConfigured) {
    return {
        data: {
            dolibarr_url: 'https://erp.example.com',
            db: { host: null, port: null, database: null, username: null, prefix: null },
            db_configured: dbConfigured,
        },
    };
}

async function mountView({ dbConfigured = true, users = [self, bob, carol] } = {}) {
    const pinia = freshPinia();
    useSessionStore().user = self;
    vi.spyOn(api, 'get').mockImplementation(async (path) => {
        if (path === 'users') {
            return { data: users.map((u) => ({ ...u })) };
        }
        if (path === 'settings') {
            return settingsResponse(dbConfigured);
        }
        throw new Error(`Unexpected GET ${path}`);
    });

    const wrapper = mount(UsersView, { global: plugins(pinia), attachTo: document.body });
    await flushPromises();

    return wrapper;
}

function switchInput(wrapper, userId, field) {
    return wrapper.find(`tr[data-user="${userId}"] [data-permission="${field}"] input`);
}

describe('UsersView', () => {
    let wrapper;

    beforeAll(() => {
        stubBrowserApis();
        window.innerWidth = 1440;
    });

    beforeEach(() => {
        vi.restoreAllMocks();
    });

    afterEach(() => {
        wrapper?.unmount();
        document.body.innerHTML = '';
    });

    it('lists users and offers deletion on every row but the current user', async () => {
        wrapper = await mountView();

        const rows = wrapper.findAll('tbody tr');
        expect(rows).toHaveLength(3);
        expect(rows[0].text()).toContain('Ada Admin');
        expect(rows[0].text()).toContain('You');
        expect(rows[0].find('[data-test="remove"]').exists()).toBe(false);
        expect(rows[1].find('[data-test="remove"]').exists()).toBe(true);
        expect(rows[1].text()).toContain('Not yet');
        expect(rows[1].text()).toContain('Never');
    });

    it('labels each switch with the permission and the user', async () => {
        wrapper = await mountView();

        const input = switchInput(wrapper, 2, 'can_write');
        expect(input.attributes('aria-label')).toBe('Write for Bob Martin');
    });

    it('shows a toggle immediately and keeps it once saved', async () => {
        wrapper = await mountView();
        const request = deferred();
        const patch = vi.spyOn(api, 'patch').mockReturnValue(request.promise);

        const input = switchInput(wrapper, 2, 'can_write');
        expect(input.element.checked).toBe(false);

        await input.setValue(true);

        expect(patch).toHaveBeenCalledWith('users/2', { json: { can_write: true } });
        expect(switchInput(wrapper, 2, 'can_write').element.checked).toBe(true);

        request.resolve({ data: { ...bob, can_write: true } });
        await flushPromises();

        expect(switchInput(wrapper, 2, 'can_write').element.checked).toBe(true);
        expect(useUsersStore().users.find((u) => u.id === 2).can_write).toBe(true);
    });

    it('rolls a toggle back and reports the failure', async () => {
        wrapper = await mountView();
        const request = deferred();
        vi.spyOn(api, 'patch').mockReturnValue(request.promise);

        await switchInput(wrapper, 2, 'can_write').setValue(true);
        expect(switchInput(wrapper, 2, 'can_write').element.checked).toBe(true);

        request.reject(new ApiError(500, 'Server Error'));
        await flushPromises();

        expect(switchInput(wrapper, 2, 'can_write').element.checked).toBe(false);
        const [message] = useNotificationsStore().queue;
        expect(message.color).toBe('error');
        expect(message.text).toContain('The change was not saved.');
    });

    it('disables write, delete, database and accounting while access is off', async () => {
        wrapper = await mountView();

        expect(switchInput(wrapper, 3, 'can_use').element.disabled).toBe(false);
        for (const field of ['can_write', 'can_delete', 'can_sql', 'can_accounting']) {
            expect(switchInput(wrapper, 3, field).element.disabled).toBe(true);
        }
        expect(switchInput(wrapper, 2, 'can_write').element.disabled).toBe(false);
        expect(switchInput(wrapper, 2, 'can_delete').element.disabled).toBe(false);
    });

    it('shows the delete permission off by default and grants it without write', async () => {
        wrapper = await mountView();
        const patch = vi
            .spyOn(api, 'patch')
            .mockResolvedValue({ data: { ...bob, can_delete: true } });

        expect(wrapper.find('thead').text()).toContain('Delete data');
        const input = switchInput(wrapper, 2, 'can_delete');
        expect(input.attributes('aria-label')).toBe('Delete data for Bob Martin');
        expect(input.element.checked).toBe(false);

        await input.setValue(true);
        await flushPromises();

        expect(patch).toHaveBeenCalledWith('users/2', { json: { can_delete: true } });
        expect(switchInput(wrapper, 2, 'can_delete').element.checked).toBe(true);
        expect(switchInput(wrapper, 2, 'can_write').element.checked).toBe(false);
    });

    it('disables database and accounting while no database is configured', async () => {
        wrapper = await mountView({ dbConfigured: false });

        expect(wrapper.find('[data-test="database-notice"]').exists()).toBe(true);
        expect(switchInput(wrapper, 2, 'can_use').element.disabled).toBe(false);
        expect(switchInput(wrapper, 2, 'can_write').element.disabled).toBe(false);
        expect(switchInput(wrapper, 2, 'can_delete').element.disabled).toBe(false);
        expect(switchInput(wrapper, 2, 'can_sql').element.disabled).toBe(true);
        expect(switchInput(wrapper, 2, 'can_accounting').element.disabled).toBe(true);
    });

    it('enables database and accounting once configured and access is on', async () => {
        wrapper = await mountView({ dbConfigured: true });

        expect(wrapper.find('[data-test="database-notice"]').exists()).toBe(false);
        expect(switchInput(wrapper, 2, 'can_sql').element.disabled).toBe(false);
        expect(switchInput(wrapper, 2, 'can_accounting').element.disabled).toBe(false);
    });

    it('gives each permission its own labelled row on a phone', async () => {
        window.innerWidth = 400;
        try {
            wrapper = await mountView();
        } finally {
            window.innerWidth = 1440;
        }

        expect(wrapper.find('table').exists()).toBe(false);
        const rows = wrapper.findAll(
            'li[data-user="2"] .users-card__permissions > .permission-switch',
        );
        expect(rows.map((row) => row.find('[data-permission]').attributes('data-permission'))).toEqual(
            ['can_use', 'can_write', 'can_delete', 'can_sql', 'can_accounting'],
        );
        expect(rows[2].text()).toContain('Delete data');
        expect(rows[2].find('input').element.disabled).toBe(false);
    });

    it('shows an invitation when nobody is registered', async () => {
        wrapper = await mountView({ users: [] });

        expect(wrapper.find('[data-test="empty"]').exists()).toBe(true);
    });
});
