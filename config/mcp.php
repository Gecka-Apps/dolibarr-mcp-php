<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// Keys left out here keep the defaults of laravel/mcp.

return [

    /*
    |--------------------------------------------------------------------------
    | Redirect URIs
    |--------------------------------------------------------------------------
    |
    | Dynamic client registration accepts a redirect URI when it starts with
    | one of these prefixes, a trailing slash being added to each. "https://"
    | lets any HTTPS client register; "http://localhost" lets desktop and
    | command line clients use a loopback address (localhost, 127.0.0.1 or
    | [::1], on any port). MCP_REDIRECT_DOMAINS narrows the list, comma
    | separated: "https://claude.ai,http://localhost".
    |
    | Private-use schemes (cursor://, vscode://) are refused unless listed in
    | MCP_CUSTOM_SCHEMES, comma separated, without "://".
    |
    */

    'redirect_domains' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('MCP_REDIRECT_DOMAINS', 'https://,http://localhost')),
    ))),

    'custom_schemes' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('MCP_CUSTOM_SCHEMES', '')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Rate limits
    |--------------------------------------------------------------------------
    |
    | requests: MCP requests per user and minute, once authenticated.
    | failed_keys: failed attempts per IP address and minute with an API key
    | this server does not know yet, each of which is checked with Dolibarr.
    | registrations: client registrations per IP address and hour.
    |
    */

    'rate_limits' => [
        'requests' => (int) env('MCP_RATE_LIMIT', 120),
        'failed_keys' => (int) env('MCP_RATE_LIMIT_FAILED_KEYS', 10),
        'registrations' => (int) env('MCP_RATE_LIMIT_REGISTRATIONS', 20),
    ],

];
