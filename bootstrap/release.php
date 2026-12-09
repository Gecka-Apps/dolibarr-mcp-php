<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// Entry point of a deployed release, required by the front controller of
// the site root once it has defined DOLIBARR_MCP_ROOT.

use App\Support\Release\IntegrityCheck;
use App\Support\Release\Provisioner;
use App\Support\Release\SiteNotWritableException;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

if (file_exists($maintenance = DOLIBARR_MCP_ROOT . '/storage/framework/maintenance.php')) {
    require $maintenance;
}

// Plain page for the failures that occur before Laravel can render one.
$fail = static function (int $status, string $title, string $body): never {
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');

    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">',
    '<meta name="viewport" content="width=device-width, initial-scale=1">',
    '<title>Dolibarr MCP</title></head>',
    '<body style="font-family: sans-serif; max-width: 40em; margin: 3em auto; padding: 0 1em; line-height: 1.5">',
    '<h1>', $title, '</h1>', $body, '</body></html>';

    exit;
};

// The files of the release are checked once, before any of them runs: the
// autoloader and the framework are as likely to be damaged as the rest.
require_once __DIR__ . '/../app/Support/Release/IntegrityCheck.php';

$integrity = new IntegrityCheck(DOLIBARR_MCP_ROOT, basename(dirname(__DIR__)));
$checked = $integrity->passed();

if (! $checked && ($problems = $integrity->problems()) !== []) {
    $list = '';

    foreach (array_slice($problems, 0, 20, true) as $path => $problem) {
        $list .= '<li><code>' . htmlspecialchars($path) . '</code> (' . $problem . ')</li>';
    }

    $more = count($problems) - 20;

    $fail(
        503,
        'The installation of Dolibarr MCP is incomplete',
        '<p>Some of its files were damaged or lost while the zip was uploaded or extracted.</p>'
        . '<p>Upload the zip again and extract it over the site, overwriting the existing files. The settings and data of the site are kept.</p>'
        . '<p>Affected files:</p><ul>' . $list . '</ul>'
        . ($more > 0 ? '<p>And ' . $more . ' more.</p>' : ''),
    );
}

require __DIR__ . '/../vendor/autoload.php';

// Laravel needs the .env file and storage before it can even report an
// error, so a site root it cannot write to gets a page of its own.
try {
    (new Provisioner(DOLIBARR_MCP_ROOT))->provision();
} catch (SiteNotWritableException $e) {
    $fail(500, 'Dolibarr MCP cannot start', '<p>' . htmlspecialchars($e->getMessage()) . '</p>');
}

// The check is recorded in storage/framework, which exists from here on.
if (! $checked) {
    $integrity->record();
}

/** @var Application $app */
$app = require_once __DIR__ . '/app.php';

$app->handleRequest(Request::capture());
