// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils';
import { api, ApiError } from '@/api/client.js';
import { pauses } from '@/stores/update.js';
import { navigation } from '@/utils/navigation.js';
import { deferred, freshPinia, plugins, stubBrowserApis } from '@/test/utils.js';
import UpdateCard from './UpdateCard.vue';

const NOTES = 'https://github.com/Gecka-Apps/dolibarr-mcp-php/releases/tag/v1.1.0';

function report(overrides = {}) {
    return {
        installed: '1.0.0',
        latest: { version: '1.1.0', notes_url: NOTES, published_at: '2026-12-01T10:00:00Z' },
        checked_at: new Date().toISOString(),
        check_error: null,
        update_available: true,
        blockers: [],
        verifiable_with: ['ed25519', 'ml-dsa-87'],
        update: null,
        last_update: null,
        ...overrides,
    };
}

function updating(phase, overrides = {}) {
    return report({
        update: {
            version: '1.1.0',
            from: '1.0.0',
            phase,
            progress: null,
            verified_by: [],
            error: null,
            busy: false,
            ...overrides,
        },
    });
}

async function mountCard(data) {
    vi.spyOn(api, 'get').mockImplementation(async (path) =>
        path === 'status' ? { version: '1.1.0' } : { data },
    );
    const wrapper = mount(UpdateCard, { global: plugins(freshPinia()) });
    await flushPromises();

    return wrapper;
}

const find = (wrapper, name) => wrapper.find(`[data-test="${name}"]`);

describe('UpdateCard', () => {
    let wrapper;

    beforeAll(() => {
        stubBrowserApis();
    });

    beforeEach(() => {
        vi.restoreAllMocks();
        vi.spyOn(pauses, 'wait').mockResolvedValue();
        vi.spyOn(navigation, 'reload').mockImplementation(() => {});
    });

    afterEach(() => {
        wrapper?.unmount();
    });

    it('shows the installed version and says when the server is up to date', async () => {
        wrapper = await mountCard(
            report({
                installed: '1.1.0',
                update_available: false,
                latest: { version: '1.1.0', notes_url: NOTES },
            }),
        );

        expect(find(wrapper, 'installed').text()).toBe('1.1.0');
        expect(find(wrapper, 'latest').text()).toBe('1.1.0');
        expect(find(wrapper, 'summary').text()).toBe('This server is up to date.');
        expect(find(wrapper, 'install').exists()).toBe(false);
        expect(find(wrapper, 'check').exists()).toBe(true);
    });

    it('offers the newer release with a link to its notes', async () => {
        wrapper = await mountCard(report());

        expect(find(wrapper, 'summary').text()).toBe('Version 1.1.0 is available.');
        expect(find(wrapper, 'notes').attributes('href')).toBe(NOTES);
        expect(find(wrapper, 'notes').attributes('target')).toBe('_blank');
        expect(find(wrapper, 'install').text()).toBe('Install 1.1.0');
    });

    it('says why the server cannot update itself instead of offering the button', async () => {
        wrapper = await mountCard(report({ blockers: ['not_writable', 'cannot_verify'] }));

        const text = find(wrapper, 'blockers').text();
        expect(text).toContain('The web server cannot write to the folder of the site');
        expect(text).toContain('This copy has no public key to verify releases with');
        expect(find(wrapper, 'summary').text()).toBe('Version 1.1.0 is available.');
        expect(find(wrapper, 'install').exists()).toBe(false);
    });

    it('hides the check when PHP cannot open HTTPS connections', async () => {
        wrapper = await mountCard(
            report({
                blockers: ['no_https'],
                latest: null,
                update_available: false,
                checked_at: null,
            }),
        );

        expect(find(wrapper, 'blockers').text()).toContain('PHP cannot open HTTPS connections');
        expect(find(wrapper, 'check').exists()).toBe(false);
        expect(find(wrapper, 'summary').exists()).toBe(false);
    });

    it('words a failed lookup and checks again on demand', async () => {
        wrapper = await mountCard(
            report({ latest: null, update_available: false, check_error: 'rate_limited' }),
        );
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: report() });

        expect(find(wrapper, 'summary').text()).toBe(
            'The release source refuses more requests for now. Try again later.',
        );

        await find(wrapper, 'check').trigger('click');
        await flushPromises();

        expect(post).toHaveBeenCalledWith('update/check');
        expect(find(wrapper, 'summary').text()).toBe('Version 1.1.0 is available.');
    });

    it('installs with one button, shows the progress and reloads once the new version runs', async () => {
        wrapper = await mountCard(report());
        const step = deferred();
        const calls = [];
        vi.spyOn(api, 'post').mockImplementation(async (path) => {
            calls.push(path);
            if (path === 'update') {
                return { data: updating('download', { progress: { done: 0, total: 1000 } }) };
            }
            if (calls.filter((call) => call === 'update/step').length === 1) {
                return {
                    data: updating('extract', {
                        progress: { done: 250, total: 1000 },
                        verified_by: ['ed25519', 'ml-dsa-87'],
                    }),
                };
            }
            await step.promise;

            return { data: updating('done', { verified_by: ['ed25519', 'ml-dsa-87'] }) };
        });

        await find(wrapper, 'install').trigger('click');
        await flushPromises();

        expect(find(wrapper, 'progress').text()).toContain('Extracting version 1.1.0');
        expect(find(wrapper, 'progress').text()).toContain('25%');
        expect(find(wrapper, 'verified').text()).toBe(
            'Signature verified with Ed25519 and ML-DSA-87.',
        );
        expect(find(wrapper, 'install').exists()).toBe(false);
        expect(find(wrapper, 'check').attributes('disabled')).toBeDefined();

        step.resolve();
        await flushPromises();

        expect(find(wrapper, 'reloading').text()).toBe(
            'Version 1.1.0 is installed. Reloading the page.',
        );
        expect(api.get).toHaveBeenCalledWith('status');
        expect(navigation.reload).toHaveBeenCalledOnce();
    });

    it('waits while another request holds the update', async () => {
        wrapper = await mountCard(report());
        let steps = 0;
        vi.spyOn(api, 'post').mockImplementation(async (path) => {
            if (path === 'update') {
                return { data: updating('download') };
            }
            steps++;

            return {
                data:
                    steps < 3
                        ? updating('download', { busy: true })
                        : updating('failed', { error: 'Boom.' }),
            };
        });

        await find(wrapper, 'install').trigger('click');
        await flushPromises();

        expect(steps).toBe(3);
        expect(pauses.wait).toHaveBeenCalledWith(1000);
    });

    it('carries on an update under way when the page opens', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({
            data: updating('failed', { error: 'The zip lacks current.php.' }),
        });
        wrapper = await mountCard(updating('extract', { progress: { done: 10, total: 100 } }));

        expect(post).toHaveBeenCalledWith('update/step');
        expect(find(wrapper, 'failed').text()).toBe(
            'The update to version 1.1.0 failed. The zip lacks current.php.',
        );
        expect(find(wrapper, 'install').text()).toBe('Try 1.1.0 again');
    });

    it('stops after repeated failures and lets the update be continued', async () => {
        wrapper = await mountCard(report());
        let failing = true;
        vi.spyOn(api, 'post').mockImplementation(async (path) => {
            if (path === 'update') {
                return { data: updating('extract', { progress: { done: 1, total: 10 } }) };
            }
            if (failing) {
                throw new ApiError(504, 'Gateway Timeout');
            }

            return { data: updating('failed', { error: 'Stopped.' }) };
        });

        await find(wrapper, 'install').trigger('click');
        await flushPromises();

        expect(api.post.mock.calls.filter(([path]) => path === 'update/step')).toHaveLength(5);
        expect(find(wrapper, 'stalled').text()).toContain('The update stopped answering.');

        failing = false;
        await find(wrapper, 'resume').trigger('click');
        await flushPromises();

        expect(find(wrapper, 'stalled').exists()).toBe(false);
        expect(find(wrapper, 'failed').exists()).toBe(true);
    });

    it('reloads when another administrator has switched the server to a new version', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({
            data: report({ installed: '1.1.0', update_available: false }),
        });
        wrapper = await mountCard(updating('extract', { progress: { done: 10, total: 100 } }));

        expect(find(wrapper, 'reloading').text()).toBe(
            'Version 1.1.0 is installed. Reloading the page.',
        );
        expect(navigation.reload).toHaveBeenCalled();
    });

    it('shows a refusal of the server', async () => {
        wrapper = await mountCard(report());
        vi.spyOn(api, 'post').mockRejectedValue(
            new ApiError(422, 'The update needs 80 MB of free disk space, and 12 MB is left.'),
        );

        await find(wrapper, 'install').trigger('click');
        await flushPromises();

        expect(find(wrapper, 'update-error').text()).toBe(
            'The update needs 80 MB of free disk space, and 12 MB is left.',
        );
    });

    it('records the last update with the algorithms that verified it', async () => {
        wrapper = await mountCard(
            report({
                installed: '1.1.0',
                update_available: false,
                last_update: {
                    version: '1.1.0',
                    from: '1.0.0',
                    verified_by: ['ed25519', 'ml-dsa-87'],
                    finished_at: 1765274400,
                },
            }),
        );

        const text = find(wrapper, 'last-update').text();
        expect(text).toMatch(
            /^Updated from version 1\.0\.0 on .+, signature verified with Ed25519 and ML-DSA-87\.$/,
        );
    });

    it('offers to try again when the report cannot be loaded', async () => {
        vi.spyOn(api, 'get').mockRejectedValueOnce(new ApiError(0, 'Failed to fetch'));
        wrapper = mount(UpdateCard, { global: plugins(freshPinia()) });
        await flushPromises();

        expect(find(wrapper, 'update-load-error').text()).toContain(
            'The server could not be reached.',
        );

        api.get.mockResolvedValue({ data: report() });
        await find(wrapper, 'update-load-error').find('button').trigger('click');
        await flushPromises();

        expect(find(wrapper, 'installed').text()).toBe('1.0.0');
    });
});
