// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils';
import { api, ApiError } from '@/api/client.js';
import { i18n } from '@/i18n/index.js';
import { useSessionStore } from '@/stores/session.js';
import { freshPinia, plugins, stubBrowserApis, user } from '@/test/utils.js';
import ToolsView from './ToolsView.vue';

const catalog = [
    {
        name: 'get_invoices',
        title: 'Get Invoices',
        description: 'Get a paginated list of invoices from Dolibarr.',
        domain: 'Invoices',
    },
    {
        name: 'get_supplier_orders',
        title: 'Get Supplier Orders',
        description: 'List supplier orders.',
        domain: 'SupplierOrders',
    },
    {
        name: 'add_invoice_line',
        title: 'Add Invoice Line',
        description: 'Add a line to a draft invoice.',
        domain: 'Invoices',
    },
    {
        name: 'get_ledger_entries',
        title: 'Get Ledger Entries',
        description: 'Read the general ledger.',
        domain: 'Accounting',
    },
];

async function mountView({ answer = { data: catalog }, canUse = true } = {}) {
    const pinia = freshPinia();
    useSessionStore().user = user({ is_admin: false, can_use: canUse });
    const get = vi
        .spyOn(api, 'get')
        .mockImplementation(async () =>
            answer instanceof Error ? Promise.reject(answer) : answer,
        );

    const wrapper = mount(ToolsView, { global: plugins(pinia), attachTo: document.body });
    await flushPromises();

    return { wrapper, get };
}

function domains(wrapper) {
    return wrapper.findAll('[data-domain]').map((section) => section.attributes('data-domain'));
}

function toolNames(wrapper) {
    return wrapper.findAll('[data-tool]').map((item) => item.attributes('data-tool'));
}

describe('ToolsView', () => {
    let wrapper;

    beforeAll(stubBrowserApis);

    beforeEach(() => {
        vi.restoreAllMocks();
    });

    afterEach(() => {
        wrapper?.unmount();
        document.body.innerHTML = '';
        i18n.global.locale.value = 'en';
    });

    it('groups the tools by domain, each sorted by name, with the count', async () => {
        ({ wrapper } = await mountView());

        expect(domains(wrapper)).toEqual(['Accounting', 'Invoices', 'SupplierOrders']);
        expect(toolNames(wrapper)).toEqual([
            'get_ledger_entries',
            'add_invoice_line',
            'get_invoices',
            'get_supplier_orders',
        ]);
        expect(wrapper.find('[data-domain="SupplierOrders"] h2').text()).toBe('Supplier orders 1');
        expect(wrapper.find('[data-domain="Invoices"] h2').text()).toBe('Invoices 2');
        expect(wrapper.find('[data-test="count"]').text()).toBe('4 tools');
        expect(wrapper.find('[data-test="intro"]').exists()).toBe(true);
    });

    it('shows names in monospace and descriptions as the server sends them', async () => {
        ({ wrapper } = await mountView());
        i18n.global.locale.value = 'fr';
        await flushPromises();

        const item = wrapper.find('[data-tool="get_invoices"]');
        expect(item.find('.app-mono').text()).toBe('get_invoices');
        expect(item.find('p').text()).toBe('Get a paginated list of invoices from Dolibarr.');
        expect(item.find('p').attributes('lang')).toBe('en');
        expect(wrapper.find('[data-domain="Invoices"] h2').text()).toContain('Factures');
    });

    it('filters on the name and the description, ignoring case', async () => {
        ({ wrapper } = await mountView());
        const input = wrapper.find('[data-test="filter"] input');

        await input.setValue('LEDGER');
        expect(toolNames(wrapper)).toEqual(['get_ledger_entries']);
        expect(wrapper.find('[data-test="count"]').text()).toBe('1 of 4 tools');

        await input.setValue('draft');
        expect(toolNames(wrapper)).toEqual(['add_invoice_line']);
        expect(domains(wrapper)).toEqual(['Invoices']);
    });

    it('says when nothing matches the filter', async () => {
        ({ wrapper } = await mountView());

        await wrapper.find('[data-test="filter"] input').setValue('payroll');

        expect(toolNames(wrapper)).toEqual([]);
        expect(wrapper.find('[data-test="no-match"]').text()).toBe('No tool matches “payroll”.');
    });

    it('shows an empty state when no tool is available', async () => {
        ({ wrapper } = await mountView({ answer: { data: [] } }));

        expect(wrapper.find('[data-test="empty"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="filter"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="count"]').text()).toBe('No tools');
    });

    it('reports a Dolibarr outage and loads again on retry', async () => {
        let get;
        ({ wrapper, get } = await mountView({
            answer: new ApiError(502, 'Dolibarr cannot be reached.'),
        }));

        const alert = wrapper.find('[data-test="load-error"]');
        expect(alert.text()).toContain('Dolibarr could not be reached');
        expect(wrapper.findAll('[data-tool]')).toHaveLength(0);

        get.mockResolvedValue({ data: catalog });
        await alert.find('button').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-test="load-error"]').exists()).toBe(false);
        expect(toolNames(wrapper)).toHaveLength(4);
    });

    it('does not ask the server for the tools of a user without access', async () => {
        let get;
        ({ wrapper, get } = await mountView({ canUse: false }));

        expect(get).not.toHaveBeenCalled();
        expect(wrapper.find('[data-test="no-access"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="count"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="intro"]').exists()).toBe(false);
    });

    it('shows the missing access when the server refuses the list', async () => {
        ({ wrapper } = await mountView({ answer: new ApiError(403, 'No access.') }));

        expect(wrapper.find('[data-test="no-access"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="load-error"]').exists()).toBe(false);
    });
});
