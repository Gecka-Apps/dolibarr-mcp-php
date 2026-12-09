<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

return [

    /*
    |--------------------------------------------------------------------------
    | REST API client
    |--------------------------------------------------------------------------
    |
    | Timeouts are in seconds. GET requests answered with 502, 503 or 504 are
    | retried, waiting retry_delay milliseconds, doubled after each attempt.
    |
    */

    'http' => [
        'timeout' => (int) env('DOLIBARR_HTTP_TIMEOUT', 30),
        'connect_timeout' => (int) env('DOLIBARR_HTTP_CONNECT_TIMEOUT', 10),
        'retries' => (int) env('DOLIBARR_HTTP_RETRIES', 2),
        'retry_delay' => (int) env('DOLIBARR_HTTP_RETRY_DELAY', 500),
    ],

    /*
    |--------------------------------------------------------------------------
    | Identity cache
    |--------------------------------------------------------------------------
    |
    | Lifetime in seconds of a resolved GET users/info answer. A null store
    | uses the default cache store.
    |
    */

    'identity' => [
        'cache_ttl' => (int) env('DOLIBARR_IDENTITY_CACHE_TTL', 60),
        'cache_store' => env('DOLIBARR_IDENTITY_CACHE_STORE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Version cache
    |--------------------------------------------------------------------------
    |
    | Lifetime in seconds of the Dolibarr version read from GET status, and
    | of the fallback kept after a failed read. A null store uses the default
    | cache store.
    |
    */

    'version' => [
        'cache_ttl' => (int) env('DOLIBARR_VERSION_CACHE_TTL', 600),
        'retry_ttl' => (int) env('DOLIBARR_VERSION_RETRY_TTL', 60),
        'cache_store' => env('DOLIBARR_VERSION_CACHE_STORE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Direct database access
    |--------------------------------------------------------------------------
    |
    | Credentials live in the instance settings. ssl_ca is the CA bundle the
    | verify_ca and verify_identity modes check the server certificate
    | against; when empty, the system bundle known to OpenSSL is used.
    |
    | statement_timeout caps each query, in seconds; the server interrupts
    | a query running longer. 0 removes the cap.
    |
    */

    'sql' => [
        'connect_timeout' => (int) env('DOLIBARR_DB_CONNECT_TIMEOUT', 10),
        'statement_timeout' => (int) env('DOLIBARR_DB_STATEMENT_TIMEOUT', 30),
        'ssl_ca' => env('DOLIBARR_DB_SSL_CA'),
    ],

];
