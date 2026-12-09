<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// Front controller of a site installed from a release zip. It stays the
// same from one version to the next: current.php names the release to run.

define('DOLIBARR_MCP_ROOT', dirname(__DIR__));

// PHP's built-in server runs this file for every request, assets included.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . urldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)))) {
    return false;
}

// current.php is read rather than included: an opcode cache configured not
// to revalidate files would keep serving the previous release.
$current = (string) @file_get_contents(DOLIBARR_MCP_ROOT . '/current.php');
$release = preg_match("/'([0-9A-Za-z.+-]+)'/", $current, $match) === 1
    ? DOLIBARR_MCP_ROOT . '/releases/' . $match[1] . '/bootstrap/release.php'
    : '';

if ($release === '' || ! is_file($release)) {
    http_response_code(503);
    exit('Dolibarr MCP is incomplete: the release named in current.php is missing. Extract the zip again.');
}

require $release;
