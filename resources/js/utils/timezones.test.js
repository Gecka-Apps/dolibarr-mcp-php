// SPDX-License-Identifier: AGPL-3.0-or-later

import { api } from '@/api/client.js';
import { fetchTimeZones, matchTimeZone } from './timezones.js';

describe('time zones', () => {
    beforeEach(() => {
        vi.restoreAllMocks();
    });

    it('loads the zones the server accepts', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: ['Pacific/Noumea', 'UTC'] });

        await expect(fetchTimeZones()).resolves.toEqual(['Pacific/Noumea', 'UTC']);
        expect(get).toHaveBeenCalledWith('timezones');
    });

    it('gives an empty list for an answer that is not one', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: { message: 'nope' } });

        await expect(fetchTimeZones()).resolves.toEqual([]);
    });

    it('finds a zone of the list by its name', () => {
        expect(matchTimeZone(['Pacific/Noumea', 'UTC'], 'Pacific/Noumea')).toBe('Pacific/Noumea');
    });

    it('finds a zone of the list under the older name a browser can report', () => {
        expect(matchTimeZone(['Asia/Kolkata', 'UTC'], 'Asia/Calcutta')).toBe('Asia/Kolkata');
        expect(matchTimeZone(['Asia/Calcutta', 'UTC'], 'Asia/Kolkata')).toBe('Asia/Calcutta');
    });

    it('finds nothing for a zone outside the list or unknown', () => {
        expect(matchTimeZone(['Pacific/Noumea'], 'Europe/Paris')).toBe('');
        expect(matchTimeZone(['Pacific/Noumea'], 'Mars/Olympus_Mons')).toBe('');
        expect(matchTimeZone(['Pacific/Noumea'], '')).toBe('');
    });
});
