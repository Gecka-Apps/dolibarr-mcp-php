// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils';
import { api, ApiError } from '@/api/client.js';
import { freshPinia, plugins, stubBrowserApis, testRouter, user } from '@/test/utils.js';
import { navigation } from '@/utils/navigation.js';
import LoginView from './LoginView.vue';

async function mountLogin(redirect = '/settings') {
    const pinia = freshPinia();
    const router = testRouter();
    await router.push({ path: '/login', query: { redirect } });
    const wrapper = mount(LoginView, { global: plugins(pinia, router), attachTo: document.body });

    return { wrapper, router };
}

async function submitKey(wrapper, key = 'secret-key') {
    await wrapper.find('input').setValue(key);
    await wrapper.find('form').trigger('submit');
    await flushPromises();
}

describe('LoginView', () => {
    let wrapper;

    beforeAll(stubBrowserApis);

    beforeEach(() => {
        vi.restoreAllMocks();
    });

    afterEach(() => {
        wrapper?.unmount();
        document.body.innerHTML = '';
    });

    it('requires a key before calling the server', async () => {
        ({ wrapper } = await mountLogin());
        const post = vi.spyOn(api, 'post');

        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(post).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('This field is required.');
    });

    it('shows a rejected key under the field and clears it on edit', async () => {
        ({ wrapper } = await mountLogin());
        vi.spyOn(api, 'post').mockRejectedValue(
            new ApiError(422, 'Invalid key.', { errors: { api_key: ['Invalid key.'] } }),
        );

        await submitKey(wrapper);
        expect(wrapper.find('.v-messages').text()).toContain('Dolibarr did not accept this key.');

        await wrapper.find('input').setValue('another-key');
        await flushPromises();
        expect(wrapper.text()).not.toContain('Dolibarr did not accept this key.');
    });

    it('refuses the encrypted form of a key before calling the server', async () => {
        ({ wrapper } = await mountLogin());
        const post = vi.spyOn(api, 'post');

        await submitKey(wrapper, 'dolcrypt:AES-256-CTR:a1b2c3d4:U2FsdGVk');

        expect(post).not.toHaveBeenCalled();
        expect(wrapper.find('.v-messages').text()).toContain(
            'the encrypted form in which Dolibarr stores the key',
        );
    });

    it('shows why Dolibarr could not check the key', async () => {
        ({ wrapper } = await mountLogin());
        vi.spyOn(api, 'post').mockRejectedValue(
            new ApiError(503, 'Refused', {
                serverMessage: 'Dolibarr answers with HTTP 503: Maintenance',
            }),
        );

        await submitKey(wrapper);

        expect(wrapper.find('.v-alert').text()).toContain(
            'Dolibarr answers with HTTP 503: Maintenance',
        );
    });

    it.each([
        [403, {}, 'you have not been given access to this server'],
        [429, { retryAfter: 30 }, 'Wait 30 seconds'],
        [503, {}, 'Dolibarr is unreachable'],
    ])('explains a %i answer', async (status, options, text) => {
        ({ wrapper } = await mountLogin());
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(status, 'Refused', options));

        await submitKey(wrapper);

        expect(wrapper.find('.v-alert').text()).toContain(text);
    });

    it('follows the redirect after signing in', async () => {
        let router;
        ({ wrapper, router } = await mountLogin());
        vi.spyOn(api, 'post').mockResolvedValue({ data: user() });

        await submitKey(wrapper);

        expect(router.currentRoute.value.fullPath).toBe('/settings');
    });

    it('loads a server page such as an OAuth authorization request', async () => {
        const authorize =
            '/oauth/authorize?client_id=abc&redirect_uri=https%3A%2F%2Fclient.example%2Fcb';
        let router;
        ({ wrapper, router } = await mountLogin(authorize));
        vi.spyOn(api, 'post').mockResolvedValue({ data: user() });
        const assign = vi.spyOn(navigation, 'assign').mockImplementation(() => {});
        vi.spyOn(console, 'warn').mockImplementation(() => {});

        await submitKey(wrapper);

        expect(assign).toHaveBeenCalledWith(authorize);
        expect(router.currentRoute.value.name).toBe('login');
    });

    it('ignores a redirect to another origin', async () => {
        let router;
        ({ wrapper, router } = await mountLogin('/\\evil.example/steal'));
        vi.spyOn(api, 'post').mockResolvedValue({ data: user() });
        const assign = vi.spyOn(navigation, 'assign').mockImplementation(() => {});

        await submitKey(wrapper);

        expect(assign).not.toHaveBeenCalled();
        expect(router.currentRoute.value.name).toBe('users');
    });
});
