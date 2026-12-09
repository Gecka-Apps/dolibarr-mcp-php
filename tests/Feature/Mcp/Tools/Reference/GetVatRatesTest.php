<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Reference\GetVatRates;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser());
});

it('reads the active rates of the company country in a single call, without the company endpoint', function () {
    $this->dolibarr->respond('GET', 'setup/dictionary/vat', $this->dolibarrFixture('vat_rate/list'));

    $result = DolibarrServer::tool(GetVatRates::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => 'setup/dictionary/vat', 'data' => ['limit' => 100, 'active' => 1, 'fk_country' => null]]])
        ->and($result['count'])->toBe(count($this->dolibarrFixture('vat_rate/list')))
        ->and(array_column($result['items'], 'taux'))->toBe(array_column($this->dolibarrFixture('vat_rate/list'), 'taux'));
});

it('reads the rates of a country, inactive ones included when asked', function () {
    DolibarrServer::tool(GetVatRates::class, ['country_id' => 1, 'include_inactive' => true])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toBe(['limit' => 100, 'active' => -1, 'fk_country' => 1]);
});

it('keeps the rate columns and leaves the accounting codes out', function () {
    $this->dolibarr->respond('GET', 'setup/dictionary/vat', [[
        'rowid' => '2498', 'entity' => '1', 'code' => '', 'type_vat' => '0', 'active' => '1', 'fk_pays' => '165',
        'fk_department_buyer' => null, 'taux' => '0', 'localtax1' => '0', 'localtax2' => '0', 'localtax1_type' => '0',
        'localtax2_type' => '0', 'use_default' => '0', 'recuperableonly' => '0', 'einvoice_vatex' => null, 'note' => 'VATrate0',
        'accountancy_code_sell' => null, 'accountancy_code_buy' => null,
    ]]);

    $result = DolibarrServer::tool(GetVatRates::class)->assertOk()->json();

    expect(array_keys($result['items'][0]))->toBe([
        'rowid', 'code', 'type_vat', 'active', 'fk_pays', 'taux', 'localtax1', 'localtax2', 'localtax1_type', 'localtax2_type', 'use_default', 'note',
    ]);
});

it('returns an empty list for a country without rates', function () {
    $this->dolibarr->respond('GET', 'setup/dictionary/vat', []);

    DolibarrServer::tool(GetVatRates::class, ['country_id' => 999])->assertOk()->assertSee('{"count":0,"items":[]}');
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(GetVatRates::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'country 0, every country' => [['country_id' => 0], 'country id'],
    'country code' => [['country_id' => 'NC'], 'country id'],
    'include inactive as text' => [['include_inactive' => 'maybe'], 'include inactive'],
    'old active flag' => [['active' => 0], 'Unknown argument(s): active.'],
]);

it('is not offered before Dolibarr 23, which lacks the endpoint', function () {
    $this->actAsMcpUser($this->mcpUser(), [], new DolibarrVersion('22.0.5'));

    DolibarrServer::tool(GetVatRates::class)->assertNotRegistered();
});

it('turns a failure into an error result', function () {
    $this->dolibarr->respond('GET', 'setup/dictionary/vat', new DolibarrApiException('Error when retrieving list of vat types', 503));

    DolibarrServer::tool(GetVatRates::class)->assertHasErrors(['Dolibarr refused the request (HTTP 503): Error when retrieving list of vat types']);
});
