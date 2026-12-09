<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\VersionResolver;
use App\Mcp\McpContext;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

it('gives the request context the version the instance reports', function () {
    $version = McpContext::current()->version;

    expect($version->known())->toBeTrue()
        ->and($version->value)->toBe($this->status['dolibarr_version'])
        ->and($version->atLeast('14'))->toBeTrue();
});

it('reads the version again from the cache, without calling Dolibarr', function () {
    $version = app(VersionResolver::class)->resolve($this->dolibarr, env('DOLIBARR_LIVE_URL'));

    expect($version->value)->toBe($this->status['dolibarr_version'])
        ->and($this->dolibarr->calls)->toBe([]);
});
