<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use App\Mcp\Tools\Reference\GetVatRates;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

it('is not offered before Dolibarr 23, which lacks the endpoint', function () {
    if (McpContext::current()->version->atLeast('23')) {
        $this->markTestSkipped('The instance runs Dolibarr 23 or newer.');
    }

    $this->callTool(GetVatRates::class)->assertNotRegistered();

    expect(fn() => $this->raw->get('setup/dictionary/vat'))->toThrow(DolibarrApiException::class, 'Not Found');
});

describe('from Dolibarr 23', function () {
    beforeEach(function () {
        if (! McpContext::current()->version->atLeast('23')) {
            $this->markTestSkipped('The VAT dictionary endpoint appears in Dolibarr 23.');
        }
    });

    it('returns the active rates of the company country in one call', function () {
        $result = $this->callTool(GetVatRates::class)->assertOk()->json();

        expect($result['count'])->toBeGreaterThan(0)
            ->and(array_unique(array_column($result['items'], 'active')))->toBe(['1'])
            ->and(count(array_unique(array_column($result['items'], 'fk_pays'))))->toBe(1)
            ->and($this->dolibarr->calls)->toHaveCount(1);

        foreach ($result['items'] as $rate) {
            expect($rate)->toHaveKeys(['rowid', 'taux', 'type_vat', 'fk_pays', 'note'])
                ->and($rate)->not->toHaveKeys(['accountancy_code_sell', 'accountancy_code_buy', 'entity']);
        }
    });

    it('returns the rates of another country, the inactive ones when asked', function () {
        $active = $this->callTool(GetVatRates::class, ['country_id' => 1])->assertOk()->json();
        $all = $this->callTool(GetVatRates::class, ['country_id' => 1, 'include_inactive' => true])->assertOk()->json();

        expect(array_unique(array_column($active['items'], 'fk_pays')))->toBe(['1'])
            ->and($all['count'])->toBeGreaterThanOrEqual($active['count']);
    });

    it('returns an empty list for a country that does not exist', function () {
        $this->callTool(GetVatRates::class, ['country_id' => 99999])->assertOk()->assertSee('{"count":0,"items":[]}');
    });

    it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
        $this->assertRefusedLocally(GetVatRates::class, $arguments, $message);
    })->with([
        'every country' => [['country_id' => 0], 'country id'],
        'company country marker' => [['country_id' => -1], 'country id'],
        'country code' => [['country_id' => 'NC'], 'country id'],
        'flag as text' => [['include_inactive' => 'all'], 'include inactive'],
        'raw filter' => [['sqlfilters' => '(t.taux:>:0)'], 'Unknown argument(s): sqlfilters.'],
    ]);
});
