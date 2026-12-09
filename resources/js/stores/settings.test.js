// SPDX-License-Identifier: AGPL-3.0-or-later

import { api } from '@/api/client.js';
import { freshPinia } from '@/test/utils.js';
import { useSettingsStore } from './settings.js';

const settings = (overrides = {}) => ({
    dolibarr_url: 'https://erp.example.com',
    timezone: 'Pacific/Noumea',
    db: {
        host: 'localhost',
        port: 3306,
        database: 'dolibarr',
        username: 'mcp',
        prefix: 'llx_',
        ssl_mode: null,
        entity: 1,
        has_password: true,
    },
    db_configured: true,
    ...overrides,
});

describe('settings store', () => {
    beforeEach(() => {
        freshPinia();
        vi.restoreAllMocks();
    });

    it('exposes whether a database is configured', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: settings({ db_configured: false }) });
        const store = useSettingsStore();

        await store.fetchSettings();

        expect(store.dbConfigured).toBe(false);
    });

    it('removes the database configuration with db: null and the stored URL and zone', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({
            data: settings({ db_configured: false }),
        });
        const store = useSettingsStore();
        store.settings = settings();

        await store.removeDatabase();

        expect(put).toHaveBeenCalledWith('settings', {
            json: { dolibarr_url: 'https://erp.example.com', timezone: 'Pacific/Noumea', db: null },
        });
        expect(store.dbConfigured).toBe(false);
    });

    it('keeps an unchosen time zone unchosen when removing the database', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({ data: settings({ timezone: null }) });
        const store = useSettingsStore();
        store.settings = settings({ timezone: null });

        await store.removeDatabase();

        expect(put.mock.calls[0][1].json.timezone).toBeNull();
    });

    it('tests the stored connection', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: false, message: 'Refused' });
        const store = useSettingsStore();

        await expect(store.testDatabase()).resolves.toEqual({ ok: false, message: 'Refused' });
        expect(post).toHaveBeenCalledWith('settings/test-db');
    });
});
