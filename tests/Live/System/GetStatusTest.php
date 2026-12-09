<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\McpContext;
use App\Mcp\Tools\System\GetStatus;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

it('returns the version Dolibarr gives the caller and the caller, nothing about the server zone', function () {
    $status = $this->callTool(GetStatus::class)->assertOk()->json();
    $identity = McpContext::current()->identity;

    expect(array_keys($status))->toBe(['dolibarr_version', 'access_locked', 'user'])
        ->and((string) $status['dolibarr_version'])->toBe((string) $this->status['dolibarr_version'])
        ->and($status['access_locked'])->toBe('0')
        ->and($status['user'])->toBe(['id' => $identity->id, 'login' => $identity->login, 'name' => $identity->name, 'admin' => $identity->admin])
        ->and($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => 'status', 'data' => []]]);
});

it('refuses any argument', function () {
    $this->assertRefusedLocally(GetStatus::class, ['verbose' => 1], 'Unknown argument(s): verbose.');
});
