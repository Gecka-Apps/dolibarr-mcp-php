<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * The trustedproxy configuration for a TRUSTED_PROXIES value.
 *
 * @return array{proxies: list<string>|string|null}
 */
function trustedProxyConfig(?string $value): array
{
    $previous = $_ENV['TRUSTED_PROXIES'] ?? null;

    if ($value === null) {
        unset($_ENV['TRUSTED_PROXIES']);
    } else {
        $_ENV['TRUSTED_PROXIES'] = $value;
    }

    try {
        return require config_path('trustedproxy.php');
    } finally {
        if ($previous === null) {
            unset($_ENV['TRUSTED_PROXIES']);
        } else {
            $_ENV['TRUSTED_PROXIES'] = $previous;
        }
    }
}

beforeEach(function () {
    Route::get('api/client-address', fn(Request $request): string => (string) $request->ip());
});

it('reads the list of trusted proxies from the environment', function (?string $value, array|string|null $proxies) {
    expect(trustedProxyConfig($value)['proxies'])->toBe($proxies);
})->with([
    'unset' => [null, null],
    'empty' => ['  ', null],
    'one address' => ['192.0.2.10', ['192.0.2.10']],
    'commas' => ['192.0.2.10, 10.0.0.0/8', ['192.0.2.10', '10.0.0.0/8']],
    'spaces' => ['10.0.0.0/8 172.16.0.0/12', ['10.0.0.0/8', '172.16.0.0/12']],
    'any proxy' => ['*', '*'],
]);

it('ignores forwarded headers when no proxy is trusted', function () {
    config()->set('trustedproxy.proxies', null);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
        ->get('api/client-address', ['X-Forwarded-For' => '203.0.113.7'])
        ->assertContent('192.0.2.10');
});

it('takes the client address from a trusted proxy only', function (string $proxy, string $address) {
    config()->set('trustedproxy.proxies', ['192.0.2.10']);

    $this->withServerVariables(['REMOTE_ADDR' => $proxy])
        ->get('api/client-address', ['X-Forwarded-For' => '203.0.113.7'])
        ->assertContent($address);
})->with([
    'trusted proxy' => ['192.0.2.10', '203.0.113.7'],
    'another sender' => ['192.0.2.99', '192.0.2.99'],
]);
