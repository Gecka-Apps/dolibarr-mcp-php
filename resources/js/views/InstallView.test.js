// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils';
import { api, ApiError } from '@/api/client.js';
import { freshPinia, plugins, stubBrowserApis, user } from '@/test/utils.js';
import InstallView from './InstallView.vue';

const ZONES = ['America/Martinique', 'Pacific/Noumea', 'UTC'];
const browser = vi.hoisted(() => ({ zone: 'Pacific/Noumea' }));

vi.mock('@/utils/timezones.js', async (importOriginal) => ({
    ...(await importOriginal()),
    browserTimeZone: () => browser.zone,
}));

async function mountInstall() {
    vi.spyOn(api, 'get').mockImplementation(async (path) => ({
        data: path === 'timezones' ? ZONES : user(),
    }));
    const wrapper = mount(InstallView, { global: plugins(freshPinia()), attachTo: document.body });
    await flushPromises();

    return wrapper;
}

function zoneField(wrapper) {
    return wrapper.findComponent({ name: 'VAutocomplete' });
}

function field(wrapper, label) {
    const control = wrapper
        .findAll('.v-text-field')
        .find((candidate) => candidate.find('label').text() === label);

    return control.find('input');
}

async function fill(
    wrapper,
    { code = 'ABCD-EFGH-JKMN-PQRS', url = 'https://erp.example.com', key = 'admin-key' } = {},
) {
    await field(wrapper, 'Installation code').setValue(code);
    await field(wrapper, 'Dolibarr address').setValue(url);
    await field(wrapper, 'Administrator API key').setValue(key);
    await wrapper.find('form').trigger('submit');
    await flushPromises();
}

describe('InstallView', () => {
    let wrapper;

    beforeAll(stubBrowserApis);

    beforeEach(async () => {
        vi.restoreAllMocks();
        browser.zone = 'Pacific/Noumea';
        wrapper = await mountInstall();
    });

    afterEach(() => {
        wrapper?.unmount();
        document.body.innerHTML = '';
    });

    it('tells where the installation code is', () => {
        expect(wrapper.text()).toContain('storage/install-code.txt');
    });

    it('sends the installation code with the address and the key', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(null);

        await fill(wrapper, { code: ' abcd-efgh-jkmn-pqrs ' });

        expect(post).toHaveBeenCalledWith('install', {
            json: {
                install_code: 'abcd-efgh-jkmn-pqrs',
                dolibarr_url: 'https://erp.example.com',
                timezone: 'Pacific/Noumea',
                api_key: 'admin-key',
            },
            quiet: [409],
        });
    });

    it('proposes the time zone of the browser from the list of the server', () => {
        expect(api.get).toHaveBeenCalledWith('timezones');
        expect(zoneField(wrapper).props('items')).toEqual(ZONES);
        expect(zoneField(wrapper).props('modelValue')).toBe('Pacific/Noumea');
    });

    it('sends the time zone chosen instead', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(null);

        await zoneField(wrapper).setValue('America/Martinique');
        await fill(wrapper);

        expect(post.mock.calls[0][1].json.timezone).toBe('America/Martinique');
    });

    it('requires a time zone when the one of the browser is not offered', async () => {
        wrapper.unmount();
        browser.zone = 'Mars/Olympus_Mons';
        wrapper = await mountInstall();
        const post = vi.spyOn(api, 'post');

        expect(zoneField(wrapper).props('modelValue')).toBeNull();

        await fill(wrapper);

        expect(post).not.toHaveBeenCalled();
        expect(zoneField(wrapper).text()).toContain('This field is required.');
    });

    it('shows a refused time zone under its field', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(
            new ApiError(422, 'Invalid.', {
                errors: { timezone: ['The timezone field must be a valid timezone.'] },
            }),
        );

        await fill(wrapper);

        expect(zoneField(wrapper).text()).toContain('The timezone field must be a valid timezone.');
    });

    it('requires the code and an https address before calling the server', async () => {
        const post = vi.spyOn(api, 'post');

        await fill(wrapper, { code: '', url: 'http://erp.example.com' });

        expect(post).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('This field is required.');
        expect(wrapper.text()).toContain('Enter a full address starting with https://.');
    });

    it('refuses the encrypted form of a key under its field before calling the server', async () => {
        const post = vi.spyOn(api, 'post');

        await fill(wrapper, { key: 'dolcrypt:AES-256-CTR:a1b2c3d4:U2FsdGVk' });

        expect(post).not.toHaveBeenCalled();
        const key = wrapper
            .findAll('.v-text-field')
            .find((candidate) => candidate.find('label').text() === 'Administrator API key');
        expect(key.find('.v-messages').text()).toContain(
            'generate a new key and copy it before saving the card',
        );
    });

    it('shows the reason Dolibarr gives under the address field', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(
            new ApiError(422, 'Unreachable.', {
                errors: {
                    dolibarr_url: ['Dolibarr answers with HTTP 503 at this URL: Maintenance'],
                },
            }),
        );

        await fill(wrapper);

        expect(wrapper.text()).toContain('Dolibarr answers with HTTP 503 at this URL: Maintenance');
    });

    it('shows a wrong code under its field', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(
            new ApiError(422, 'Wrong code.', {
                errors: { install_code: ['This is not the installation code of this server.'] },
            }),
        );

        await fill(wrapper);

        expect(wrapper.text()).toContain('This is not the installation code of this server.');
    });
});
