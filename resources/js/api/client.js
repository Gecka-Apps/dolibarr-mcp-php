// SPDX-License-Identifier: AGPL-3.0-or-later

import ky, { HTTPError } from 'ky';

const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS']);

/**
 * Error raised by every API call. `status` is 0 when no response arrived;
 * `errors` holds Laravel's field messages on a 422; `serverMessage` is the
 * message of the JSON body, null when the answer had none.
 */
export class ApiError extends Error {
    constructor(
        status,
        message,
        { errors = {}, retryAfter = null, serverMessage = null, cause } = {},
    ) {
        super(message, { cause });
        this.name = 'ApiError';
        this.status = status;
        this.errors = errors;
        this.retryAfter = retryAfter;
        this.serverMessage = serverMessage;
    }

    get isValidation() {
        return this.status === 422;
    }
}

const handlers = {
    onUnauthorized: null,
    onNotInstalled: null,
};

/**
 * Registers the reactions to a session that ended (401) and to a server that
 * is not installed yet (409). Each call names the statuses it handles itself
 * through its `quiet` option.
 */
export function setApiHandlers({ onUnauthorized = null, onNotInstalled = null }) {
    handlers.onUnauthorized = onUnauthorized;
    handlers.onNotInstalled = onNotInstalled;
}

function readCookie(name) {
    const prefix = `${name}=`;
    const entry = document.cookie.split('; ').find((part) => part.startsWith(prefix));

    return entry ? decodeURIComponent(entry.slice(prefix.length)) : null;
}

/**
 * Laravel expects the XSRF-TOKEN cookie value back in X-XSRF-TOKEN. Until
 * that cookie exists, the plain token rendered in the page head is accepted
 * as X-CSRF-TOKEN instead.
 */
export function csrfHeaders() {
    const cookie = readCookie('XSRF-TOKEN');
    if (cookie) {
        return { 'X-XSRF-TOKEN': cookie };
    }

    const meta = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

    return meta ? { 'X-CSRF-TOKEN': meta } : {};
}

function parseRetryAfter(value) {
    const seconds = Number.parseInt(value ?? '', 10);

    return Number.isFinite(seconds) && seconds > 0 ? seconds : null;
}

function toApiError(error, quiet) {
    if (!(error instanceof HTTPError)) {
        return new ApiError(0, error.message, { cause: error });
    }

    const { status, headers } = error.response;
    const data = error.data && typeof error.data === 'object' ? error.data : {};
    const apiError = new ApiError(status, data.message || error.message, {
        errors: data.errors ?? {},
        retryAfter: parseRetryAfter(headers.get('Retry-After')),
        serverMessage: typeof data.message === 'string' && data.message ? data.message : null,
        cause: error,
    });

    if (!quiet.includes(status)) {
        if (status === 401) {
            handlers.onUnauthorized?.(apiError);
        } else if (status === 409) {
            handlers.onNotInstalled?.(apiError);
        }
    }

    return apiError;
}

export function createApiClient({
    fetch = (...args) => globalThis.fetch(...args),
    baseUrl = '/api/',
} = {}) {
    const http = ky.create({
        baseUrl,
        fetch,
        retry: 0,
        timeout: 30000,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });

    async function request(method, path, { json, quiet = [] } = {}) {
        const headers = SAFE_METHODS.has(method) ? {} : csrfHeaders();
        const lang = document.documentElement.lang;
        if (lang) {
            headers['Accept-Language'] = lang;
        }

        let response;
        try {
            response = await http(path, { method, json, headers });
        } catch (error) {
            throw toApiError(error, quiet);
        }

        const body = response.status === 204 ? '' : await response.text();

        return body ? JSON.parse(body) : null;
    }

    return {
        get: (path, options) => request('GET', path, options),
        post: (path, options) => request('POST', path, options),
        put: (path, options) => request('PUT', path, options),
        patch: (path, options) => request('PATCH', path, options),
        delete: (path, options) => request('DELETE', path, options),
    };
}

export const api = createApiClient();
