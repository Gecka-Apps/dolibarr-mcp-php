// SPDX-License-Identifier: AGPL-3.0-or-later

import { h } from 'vue';
import { flushPromises, mount } from '@vue/test-utils';
import { api, ApiError } from '@/api/client.js';
import { freshPinia, plugins, stubBrowserApis } from '@/test/utils.js';
import SettingsView from './SettingsView.vue';

const ZONES = ['America/Martinique', 'Pacific/Noumea', 'UTC'];

const configured = {
    dolibarr_url: 'https://erp.example.com/api/index.php',
    timezone: 'Pacific/Noumea',
    db: {
        host: 'db.internal',
        port: null,
        database: 'dolibarr',
        username: 'mcp',
        prefix: null,
        ssl_mode: null,
        entity: null,
        has_password: true,
    },
    db_configured: true,
};

const unconfigured = {
    dolibarr_url: 'https://erp.example.com',
    timezone: 'Pacific/Noumea',
    db: {
        host: null,
        port: null,
        database: null,
        username: null,
        prefix: null,
        ssl_mode: null,
        entity: null,
        has_password: false,
    },
    db_configured: false,
};

// jsdom lacks the viewport API Vuetify overlays rely on.
const ConfirmDialogStub = {
    props: ['modelValue', 'title', 'text', 'confirmLabel', 'loading'],
    emits: ['confirm'],
    setup(props, { emit }) {
        return () =>
            props.modelValue
                ? h('div', { 'data-test': 'confirm' }, [
                      h('p', props.text),
                      h(
                          'button',
                          { type: 'button', onClick: () => emit('confirm') },
                          props.confirmLabel,
                      ),
                  ])
                : null;
    },
};

async function mountSettings(settings) {
    const pinia = freshPinia();
    vi.spyOn(api, 'get').mockImplementation(async (path) => ({
        data: path === 'timezones' ? ZONES : settings,
    }));
    const wrapper = mount(SettingsView, {
        global: {
            ...plugins(pinia),
            stubs: { ConfirmDialog: ConfirmDialogStub, UpdateCard: true },
        },
        attachTo: document.body,
    });
    await flushPromises();

    return wrapper;
}

function field(wrapper, label) {
    const control = wrapper
        .findAll('.v-text-field')
        .find((candidate) => candidate.find('label').text() === label);

    return control.find('input');
}

describe('SettingsView', () => {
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

    it('shows the MCP endpoint of this origin', async () => {
        wrapper = await mountSettings(configured);

        expect(wrapper.find('[data-test="endpoint"]').text()).toBe(`${window.location.origin}/mcp`);
    });

    it('shows the version card next to the MCP endpoint, outside the settings form', async () => {
        wrapper = await mountSettings(configured);
        const aside = wrapper.find('.settings-grid__aside');

        expect(aside.find('[data-test="endpoint"]').exists()).toBe(true);
        expect(aside.findComponent({ name: 'UpdateCard' }).exists()).toBe(true);
        expect(wrapper.find('form').findComponent({ name: 'UpdateCard' }).exists()).toBe(false);
    });

    it('keeps the stored password and sends unset fields as null', async () => {
        wrapper = await mountSettings(configured);
        const put = vi.spyOn(api, 'put').mockResolvedValue({ data: configured });

        await field(wrapper, 'Database name').setValue('erp');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(put).toHaveBeenCalledWith('settings', {
            json: {
                dolibarr_url: 'https://erp.example.com/api/index.php',
                timezone: 'Pacific/Noumea',
                db: {
                    host: 'db.internal',
                    port: null,
                    database: 'erp',
                    username: 'mcp',
                    prefix: null,
                    ssl_mode: null,
                    entity: null,
                },
            },
        });
    });

    it('sends an empty password to remove the stored one', async () => {
        wrapper = await mountSettings(configured);
        const put = vi.spyOn(api, 'put').mockResolvedValue({ data: configured });

        const clear = wrapper
            .findAll('button')
            .find((button) => button.text() === 'Remove stored password');
        await clear.trigger('click');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(put.mock.calls[0][1].json.db.password).toBe('');
    });

    it('sends db: null while no connection is being set up', async () => {
        wrapper = await mountSettings(unconfigured);
        const put = vi.spyOn(api, 'put').mockResolvedValue({ data: unconfigured });

        expect(wrapper.find('[data-test="db-empty"]').exists()).toBe(true);
        await field(wrapper, 'Dolibarr address').setValue('https://erp.example.com/');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(wrapper.find('[data-test="url-change-warning"]').exists()).toBe(false);
        expect(put).toHaveBeenCalledWith('settings', {
            json: {
                dolibarr_url: 'https://erp.example.com/',
                timezone: 'Pacific/Noumea',
                db: null,
            },
        });
    });

    it('refuses a Dolibarr address without https', async () => {
        wrapper = await mountSettings(unconfigured);
        const put = vi.spyOn(api, 'put');

        await field(wrapper, 'Dolibarr address').setValue('http://erp2.example.com');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(put).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('Enter a full address starting with https://.');
    });

    it('refuses the encrypted form of a key for a new Dolibarr address', async () => {
        wrapper = await mountSettings(unconfigured);
        const put = vi.spyOn(api, 'put');

        await field(wrapper, 'Dolibarr address').setValue('https://erp2.example.com');
        await field(wrapper, 'Your administrator API key on the new Dolibarr').setValue(
            'dolcrypt:AES-256-CTR:a1b2c3d4:U2FsdGVk',
        );
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(put).not.toHaveBeenCalled();
        expect(wrapper.find('[data-test="confirm"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('the encrypted form in which Dolibarr stores the key');
    });

    it('asks for a key of the new Dolibarr and confirmation before changing the address', async () => {
        wrapper = await mountSettings(unconfigured);
        const put = vi.spyOn(api, 'put').mockResolvedValue({
            data: { ...unconfigured, dolibarr_url: 'https://erp2.example.com' },
        });

        await field(wrapper, 'Dolibarr address').setValue('https://erp2.example.com');
        expect(wrapper.find('[data-test="url-change-warning"]').text()).toContain(
            'erases the stored API key of every user',
        );

        await wrapper.find('form').trigger('submit');
        await flushPromises();
        expect(put).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('This field is required.');

        await field(wrapper, 'Your administrator API key on the new Dolibarr').setValue('new-key');
        await wrapper.find('form').trigger('submit');
        await flushPromises();
        expect(put).not.toHaveBeenCalled();
        const dialog = wrapper.find('[data-test="confirm"]');
        expect(dialog.text()).toContain('Every stored API key will be erased.');

        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { id: 1, is_admin: true } });
        await dialog.find('button').trigger('click');
        await flushPromises();

        expect(put).toHaveBeenCalledWith('settings', {
            json: {
                dolibarr_url: 'https://erp2.example.com',
                timezone: 'Pacific/Noumea',
                api_key: 'new-key',
                db: null,
            },
        });
        expect(get).toHaveBeenCalledWith('auth/me', expect.anything());
    });

    it('requires the password again when the database host changes', async () => {
        wrapper = await mountSettings(configured);
        const put = vi.spyOn(api, 'put').mockResolvedValue({ data: configured });

        await field(wrapper, 'Host').setValue('db.elsewhere');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(put).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('Enter the password again');

        await field(wrapper, 'Password').setValue('n3w');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(put.mock.calls[0][1].json.db).toMatchObject({
            host: 'db.elsewhere',
            password: 'n3w',
        });
    });

    it('maps nested validation errors onto the database fields', async () => {
        wrapper = await mountSettings(configured);
        vi.spyOn(api, 'put').mockRejectedValue(
            new ApiError(422, 'The db.host field is required.', {
                errors: { 'db.host': ['The host cannot be resolved.'] },
            }),
        );

        await field(wrapper, 'Database name').setValue('erp');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(wrapper.text()).toContain('The host cannot be resolved.');
    });

    it('shows the stored time zone without a prompt', async () => {
        wrapper = await mountSettings(configured);

        expect(wrapper.findComponent({ name: 'VAutocomplete' }).props('modelValue')).toBe(
            'Pacific/Noumea',
        );
        expect(wrapper.find('[data-test="timezone-missing"]').exists()).toBe(false);
    });

    it('changes the time zone without asking for a key or a confirmation', async () => {
        wrapper = await mountSettings(configured);
        const put = vi.spyOn(api, 'put').mockResolvedValue({
            data: { ...configured, timezone: 'America/Martinique' },
        });

        await wrapper.findComponent({ name: 'VAutocomplete' }).setValue('America/Martinique');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(wrapper.find('[data-test="confirm"]').exists()).toBe(false);
        expect(put.mock.calls[0][1].json.timezone).toBe('America/Martinique');
        expect(put.mock.calls[0][1].json).not.toHaveProperty('api_key');
    });

    it('leaves an unchosen time zone empty, with a prompt, and never fills it in', async () => {
        wrapper = await mountSettings({ ...configured, timezone: null });
        const put = vi
            .spyOn(api, 'put')
            .mockResolvedValue({ data: { ...configured, timezone: null } });

        expect(wrapper.findComponent({ name: 'VAutocomplete' }).props('modelValue')).toBeNull();
        expect(wrapper.find('[data-test="timezone-missing"]').text()).toContain(
            'No time zone is chosen, so dates are read in UTC.',
        );

        await field(wrapper, 'Database name').setValue('erp');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(put.mock.calls[0][1].json.timezone).toBeNull();
    });

    it('shows a refused time zone under its field', async () => {
        wrapper = await mountSettings(configured);
        vi.spyOn(api, 'put').mockRejectedValue(
            new ApiError(422, 'Invalid.', {
                errors: { timezone: ['The timezone field must be a valid timezone.'] },
            }),
        );

        await wrapper.findComponent({ name: 'VAutocomplete' }).setValue('UTC');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(wrapper.findComponent({ name: 'VAutocomplete' }).text()).toContain(
            'The timezone field must be a valid timezone.',
        );
    });
});
