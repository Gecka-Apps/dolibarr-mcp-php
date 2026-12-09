<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Proposals\DeleteProposal;
use Tests\Live\Proposals\SeedsProposals;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsProposals::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

afterEach(function () {
    $this->deleteSeeds();
});

it('deletes a proposal of any status with its lines and confirms it is gone', function (string $status) {
    $id = $this->seedProposal($status);
    $ref = $this->raw->get("proposals/{$id}")['ref'];

    $deleted = $this->callTool(DeleteProposal::class, ['proposal_id' => $id])->assertOk()->json()['deleted'];

    expect((int) $deleted['id'])->toBe($id)
        ->and($deleted['ref'])->toBe($ref)
        ->and($deleted)->toHaveKeys(['socid', 'status', 'total_ttc'])
        ->and(fn() => $this->raw->get("proposals/{$id}"))->toThrow(DolibarrApiException::class)
        ->and(array_map(fn(array $call): string => "{$call['method']} {$call['path']}", $this->dolibarr->calls))
        ->toBe(["GET proposals/{$id}", "DELETE proposals/{$id}", "GET proposals/{$id}"]);
})->with(['draft', 'validated', 'signed', 'not_signed', 'billed']);

it('reports a proposal that does not exist, deleting nothing', function () {
    $this->callTool(DeleteProposal::class, ['proposal_id' => 999999999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(DeleteProposal::class, $arguments, $message);
})->with([
    'no identifier' => [[], 'proposal id'],
    'identifier 0' => [['proposal_id' => 0], 'proposal id'],
    'reference' => [['proposal_id' => 'PR2608-0042'], 'proposal id'],
    'list of identifiers' => [['proposal_id' => [1, 2]], 'proposal id'],
    'unknown argument' => [['proposal_id' => 1, 'force' => true], 'Unknown argument(s): force.'],
]);
