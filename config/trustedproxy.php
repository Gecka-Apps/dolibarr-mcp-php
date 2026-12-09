<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

$proxies = preg_split('/[\s,]+/', (string) env('TRUSTED_PROXIES', ''), -1, PREG_SPLIT_NO_EMPTY);

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | Addresses or CIDR ranges of the reverse proxies in front of the server,
    | separated by commas or spaces, or * for any. The client address of a
    | request relayed by one of them is read from X-Forwarded-For, which the
    | rate limits rely on. Empty, forwarded headers are ignored.
    |
    */

    'proxies' => match (true) {
        $proxies === [] => null,
        in_array('*', $proxies, true) => '*',
        default => $proxies,
    },

];
