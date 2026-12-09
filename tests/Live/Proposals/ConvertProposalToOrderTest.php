<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Proposals\ConvertProposalToOrder;
use Tests\Live\Proposals\SeedsProposals;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsProposals::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

afterEach(function () {
    $this->deleteSeeds();
});

it('creates a draft order from a signed proposal, with its lines, linked to it', function () {
    $id = $this->seedProposal('signed');

    $order = $this->callTool(ConvertProposalToOrder::class, ['proposal_id' => $id])->assertOk()->json();
    $this->track('orders', (int) $order['id']);
    $stored = $this->raw->get("orders/{$order['id']}");

    expect(array_keys($order))->toEqualCanonicalizing(array_values(array_intersect(EntityDefinition::of('order')->summary(), array_keys($order))))
        ->and(array_diff(['id', 'ref', 'socid', 'total_ht'], array_keys($order)))->toBe([])
        ->and((string) $order['socid'])->toBe((string) $this->seedCustomer())
        ->and((float) $order['total_ht'])->toBe(250.0)
        ->and((int) $stored['status'])->toBe(0)
        ->and(array_column($stored['lines'], 'desc'))->toBe(['MCP live test line A', 'MCP live test line B'])
        ->and($stored['linkedObjectsIds']['propal'] ?? [])->toContain((string) $id);

    $this->assertNoRawTimestamps($order, 'order');
});

it('refuses a proposal that is not signed, creating no order', function (string $status) {
    $id = $this->seedProposal($status);

    $this->callTool(ConvertProposalToOrder::class, ['proposal_id' => $id])
        ->assertHasErrors(["is {$status}: only a proposal that is signed can be converted to an order."]);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(["proposals/{$id}"]);
})->with(['draft', 'validated', 'not_signed', 'billed']);

it('creates no order for a restricted user from the proposal of a third party they cannot see', function () {
    $this->actAsRestrictedUser();
    $id = $this->seedProposal('signed');

    $this->callTool(ConvertProposalToOrder::class, ['proposal_id' => $id])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 403)']);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(["proposals/{$id}"])
        ->and($this->raw->list('orders', ['limit' => 5, 'sqlfilters' => "(t.fk_soc:=:{$this->seedCustomer()})"]))->toBe([]);
});

it('reports a proposal that does not exist, creating no order', function () {
    $this->callTool(ConvertProposalToOrder::class, ['proposal_id' => 999999999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['proposals/999999999']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(ConvertProposalToOrder::class, $arguments, $message);
})->with([
    'no identifier' => [[], 'proposal id'],
    'identifier 0' => [['proposal_id' => 0], 'proposal id'],
    'reference' => [['proposal_id' => 'PR2608-0042'], 'proposal id'],
    'order date' => [['proposal_id' => 1, 'date' => '2026-12-02'], 'Unknown argument(s): date.'],
]);
