<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

return [

    /*
    |--------------------------------------------------------------------------
    | Release source
    |--------------------------------------------------------------------------
    |
    | Repository whose latest release the administration page offers, as
    | "owner/name", and the base URL of the GitHub REST API answering for it.
    | A fork or a mirror speaking the same API changes either.
    |
    */

    'repository' => env('RELEASES_REPOSITORY', 'Gecka-Apps/dolibarr-mcp-php'),

    'api_url' => rtrim((string) env('RELEASES_API_URL', 'https://api.github.com'), '/'),

    /*
    |--------------------------------------------------------------------------
    | Release check
    |--------------------------------------------------------------------------
    |
    | Hours a successful lookup of the latest release is kept, and minutes a
    | failed one is, before the administration page asks the source again.
    |
    */

    'check_hours' => (int) env('RELEASES_CHECK_HOURS', 6),

    'retry_minutes' => (int) env('RELEASES_RETRY_MINUTES', 15),

    /*
    |--------------------------------------------------------------------------
    | Update steps
    |--------------------------------------------------------------------------
    |
    | Seconds of work each update request does before it hands back to the
    | interface, kept under a third of max_execution_time when PHP sets one.
    |
    */

    'step_seconds' => (int) env('UPDATE_STEP_SECONDS', 10),

];
