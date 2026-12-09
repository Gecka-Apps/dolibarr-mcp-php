// SPDX-License-Identifier: AGPL-3.0-or-later

import { dolibarrApiUrl, httpsUrl, plainApiKey } from './validators.js';

describe('plainApiKey', () => {
    it.each([
        ['f3a9c1d2e4b5a6978877665544332211', true],
        ['', true],
        ['abcdolcrypt:AES-256-CTR:x', true],
        ['dolcrypt:AES-256-CTR:a1b2c3:U2Fsd', false],
        [' DOLCRYPT:AES-256-CTR:a1b2c3:U2Fsd ', false],
        ['dolobfuscation:AES-256-CTR:a1b2c3:U2Fsd', false],
        ['crypted:c2VjcmV0', false],
    ])('validates %j as %s', (value, valid) => {
        expect(plainApiKey.$validator(value)).toBe(valid);
    });
});

describe('httpsUrl', () => {
    it.each([
        ['https://erp.example.com', true],
        ['', true],
        ['http://erp.example.com', false],
        ['ftp://erp.example.com', false],
        ['erp.example.com', false],
    ])('validates %j as %s', (value, valid) => {
        expect(httpsUrl.$validator(value)).toBe(valid);
    });
});

describe('dolibarrApiUrl', () => {
    it.each([
        ['https://erp.example.com', 'https://erp.example.com/api/index.php'],
        [' https://erp.example.com/ ', 'https://erp.example.com/api/index.php'],
        ['https://erp.example.com/api/', 'https://erp.example.com/api/index.php'],
        ['https://erp.example.com/api/index.php/', 'https://erp.example.com/api/index.php'],
        [
            'https://erp.example.com/api/index.php?foo=bar#x',
            'https://erp.example.com/api/index.php',
        ],
        [
            'https://example.com/dolibarr/htdocs/',
            'https://example.com/dolibarr/htdocs/api/index.php',
        ],
    ])('reads %j as %j', (value, expected) => {
        expect(dolibarrApiUrl(value)).toBe(expected);
    });
});
