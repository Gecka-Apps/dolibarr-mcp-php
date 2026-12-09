// SPDX-License-Identifier: AGPL-3.0-or-later

import { ApiError, createApiClient, setApiHandlers } from './client.js';

function jsonResponse(status, body, headers = {}) {
    return new Response(body === undefined ? null : JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json', ...headers },
    });
}

function clearCookies() {
    for (const entry of document.cookie.split('; ')) {
        const name = entry.split('=')[0];
        if (name) {
            document.cookie = `${name}=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/`;
        }
    }
}

describe('api client', () => {
    let fetch;
    let api;

    beforeEach(() => {
        fetch = vi.fn();
        api = createApiClient({ fetch, baseUrl: 'http://localhost/api/' });
        clearCookies();
        document.head.innerHTML = '';
        setApiHandlers({});
    });

    it('resolves paths under /api/ and parses JSON', async () => {
        fetch.mockResolvedValue(jsonResponse(200, { installed: true, authenticated: false }));

        await expect(api.get('status')).resolves.toEqual({ installed: true, authenticated: false });

        const request = fetch.mock.calls[0][0];
        expect(new URL(request.url).pathname).toBe('/api/status');
        expect(request.headers.get('Accept')).toBe('application/json');
    });

    it('sends the decoded XSRF cookie on non-GET requests only', async () => {
        document.cookie = 'XSRF-TOKEN=abc%3D%3Ddef; path=/';
        const bodies = [];
        fetch.mockImplementation(async (request) => {
            bodies.push(await request.clone().text());
            return jsonResponse(200, { data: {} });
        });

        await api.post('auth/login', { json: { api_key: 'k' } });
        await api.get('auth/me');

        const [post] = fetch.mock.calls[0];
        const [get] = fetch.mock.calls[1];
        expect(post.headers.get('X-XSRF-TOKEN')).toBe('abc==def');
        expect(JSON.parse(bodies[0])).toEqual({ api_key: 'k' });
        expect(get.headers.has('X-XSRF-TOKEN')).toBe(false);
    });

    it('falls back to the page CSRF token while no cookie is set', async () => {
        document.head.innerHTML = '<meta name="csrf-token" content="plain-token">';
        fetch.mockResolvedValue(jsonResponse(204));

        await expect(api.delete('users/3')).resolves.toBeNull();

        const [request] = fetch.mock.calls[0];
        expect(request.headers.get('X-CSRF-TOKEN')).toBe('plain-token');
        expect(request.headers.has('X-XSRF-TOKEN')).toBe(false);
    });

    it('maps a 422 onto an ApiError carrying the field errors', async () => {
        fetch.mockResolvedValue(
            jsonResponse(422, {
                message: 'The api key field is invalid.',
                errors: { api_key: ['The api key field is invalid.'] },
            }),
        );

        const error = await api.post('auth/login', { json: { api_key: 'bad' } }).catch((e) => e);

        expect(error).toBeInstanceOf(ApiError);
        expect(error.status).toBe(422);
        expect(error.isValidation).toBe(true);
        expect(error.message).toBe('The api key field is invalid.');
        expect(error.errors).toEqual({ api_key: ['The api key field is invalid.'] });
    });

    it('reads Retry-After on a 429', async () => {
        fetch.mockResolvedValue(
            jsonResponse(429, { message: 'Too Many Attempts.' }, { 'Retry-After': '42' }),
        );

        const error = await api.post('auth/login', { json: {} }).catch((e) => e);

        expect(error.status).toBe(429);
        expect(error.retryAfter).toBe(42);
    });

    it('keeps the message of the server apart from the transport one', async () => {
        fetch.mockResolvedValueOnce(
            jsonResponse(503, { message: 'Dolibarr answers with HTTP 503: Maintenance' }),
        );
        fetch.mockResolvedValueOnce(new Response('<html>Bad gateway</html>', { status: 503 }));

        const withMessage = await api.post('auth/login', { json: {} }).catch((e) => e);
        const withoutMessage = await api.post('auth/login', { json: {} }).catch((e) => e);

        expect(withMessage.serverMessage).toBe('Dolibarr answers with HTTP 503: Maintenance');
        expect(withoutMessage.serverMessage).toBeNull();
    });

    it('calls the unauthorized handler on a 401 unless the call handles it', async () => {
        const onUnauthorized = vi.fn();
        setApiHandlers({ onUnauthorized });
        fetch.mockImplementation(async () => jsonResponse(401, { message: 'Unauthenticated.' }));

        await expect(api.get('users')).rejects.toMatchObject({ status: 401 });
        expect(onUnauthorized).toHaveBeenCalledTimes(1);

        await expect(api.get('auth/me', { quiet: [401] })).rejects.toMatchObject({ status: 401 });
        expect(onUnauthorized).toHaveBeenCalledTimes(1);
    });

    it('calls the not-installed handler on a 409', async () => {
        const onNotInstalled = vi.fn();
        setApiHandlers({ onNotInstalled });
        fetch.mockResolvedValue(jsonResponse(409, { message: 'Not installed.' }));

        await expect(api.get('users')).rejects.toMatchObject({ status: 409 });
        expect(onNotInstalled).toHaveBeenCalledTimes(1);
    });

    it('reports a network failure as status 0', async () => {
        fetch.mockRejectedValue(new TypeError('Failed to fetch'));

        const error = await api.get('status').catch((e) => e);

        expect(error).toBeInstanceOf(ApiError);
        expect(error.status).toBe(0);
    });
});
