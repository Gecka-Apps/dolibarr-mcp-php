// SPDX-License-Identifier: AGPL-3.0-or-later

import { mount } from '@vue/test-utils';
import { freshPinia, plugins, stubBrowserApis, user } from '@/test/utils.js';
import { useSessionStore } from '@/stores/session.js';
import AccountView from './AccountView.vue';

function mountAccount(overrides = {}) {
    const pinia = freshPinia();
    useSessionStore().user = user({ is_admin: false, ...overrides });

    return mount(AccountView, { global: plugins(pinia), attachTo: document.body });
}

describe('AccountView', () => {
    let wrapper;

    beforeAll(stubBrowserApis);

    afterEach(() => {
        wrapper?.unmount();
        document.body.innerHTML = '';
    });

    it('shows the MCP server address of this origin with a copy button', async () => {
        wrapper = mountAccount();
        const writeText = vi.fn().mockResolvedValue();
        Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });

        expect(wrapper.find('[data-test="endpoint"]').text()).toBe(`${window.location.origin}/mcp`);

        await wrapper.find('button[aria-label="Copy address"]').trigger('click');

        expect(writeText).toHaveBeenCalledWith(`${window.location.origin}/mcp`);
    });

    it('states whether the user may delete Dolibarr data', () => {
        wrapper = mountAccount();

        const denied = wrapper.find('[data-permission="can_delete"]');
        expect(denied.text()).toContain('Delete data');
        expect(denied.text()).toContain('cannot be undone');
        expect(denied.classes()).not.toContain('is-granted');

        wrapper.unmount();
        wrapper = mountAccount({ can_delete: true });

        expect(wrapper.find('[data-permission="can_delete"]').classes()).toContain('is-granted');
    });

    it('explains how to get access instead to a user who has none', () => {
        wrapper = mountAccount({ can_use: false });

        expect(wrapper.find('[data-test="endpoint"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="no-access"]').exists()).toBe(true);
    });
});
