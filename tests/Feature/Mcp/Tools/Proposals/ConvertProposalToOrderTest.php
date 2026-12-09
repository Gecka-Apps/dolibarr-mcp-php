<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Proposals\ConvertProposalToOrder;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['propal.lire', 'commande.creer']);
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture('proposal/signed'));
    $this->dolibarr->respond('POST', 'orders/createfromproposal/500', $this->dolibarrFixture('proposal/order'));
});

it('creates the order from a signed proposal and returns it in the order summary shape', function () {
    $order = DolibarrServer::tool(ConvertProposalToOrder::class, ['proposal_id' => 500])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'proposals/500', 'data' => []],
        ['method' => 'POST', 'path' => 'orders/createfromproposal/500', 'data' => []],
    ])
        ->and($order)->toMatchArray(['id' => 1005, 'ref' => 'REF-0009', 'socid' => 162])
        ->and(array_diff(array_keys($order), EntityDefinition::of('order')->summary()))->toBe([])
        ->and($order['date'])->toMatch('/^\d{4}-\d{2}-\d{2}$/');
});

it('refuses a proposal that is not signed, which Dolibarr would convert anyway', function (string $fixture, string $status, string $ref) {
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture("proposal/{$fixture}"));

    DolibarrServer::tool(ConvertProposalToOrder::class, ['proposal_id' => 500])
        ->assertHasErrors(["Proposal {$ref} is {$status}: only a proposal that is signed can be converted to an order."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with([['draft', 'draft', 'REF-0007'], ['validated', 'validated', 'REF-0008']]);

it('requires the right to read proposals and to create orders', function () {
    expect(app(ConvertProposalToOrder::class)->requiredRights())->toBe(['propal.lire', 'commande.creer']);
});
