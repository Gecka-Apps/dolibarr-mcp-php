<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\GetPaymentModes;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['facture.lire']);
    $this->modes = $this->dolibarrFixture('payment_mode/list');
    $this->dolibarr->respond('GET', 'setup/dictionary/payment_types', $this->modes);
});

it('lists the active payment modes with their id, code and label', function () {
    $result = DolibarrServer::tool(GetPaymentModes::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => 'setup/dictionary/payment_types', 'data' => ['limit' => 100]]])
        ->and($result['count'])->toBe(6)
        ->and($result['items'][1])->toBe(['id' => 7, 'code' => 'CHQ', 'label' => 'Label 2'])
        ->and(array_column($result['items'], 'code'))->toBe(['CB', 'CHQ', 'LIQ', 'PAY', 'PRE', 'VIR']);
});

it('leaves out the modes for supplier payments only', function () {
    $this->modes[] = ['id' => '60', 'code' => 'LCR', 'type' => '1', 'label' => 'Supplier only', 'module' => null];
    $this->modes[] = ['id' => '61', 'code' => 'TIP', 'type' => '0', 'label' => 'Customer only', 'module' => null];
    $this->dolibarr->respond('GET', 'setup/dictionary/payment_types', $this->modes);

    $codes = array_column(DolibarrServer::tool(GetPaymentModes::class)->json()['items'], 'code');

    expect($codes)->not->toContain('LCR')->toContain('TIP');
});

it('takes no argument', function () {
    DolibarrServer::tool(GetPaymentModes::class, ['type' => 0])->assertHasErrors(['Unknown argument(s): type.']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('reports a refusal of Dolibarr', function () {
    $this->dolibarr->respond('GET', 'setup/dictionary/payment_types', new DolibarrApiException('Forbidden', 403));

    DolibarrServer::tool(GetPaymentModes::class)->assertHasErrors(['HTTP 403']);
});
