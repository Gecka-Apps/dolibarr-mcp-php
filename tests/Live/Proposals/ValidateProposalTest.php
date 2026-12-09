<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Proposals\ValidateProposal;
use Tests\Live\Proposals\SeedsProposals;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsProposals::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

afterEach(function () {
    $this->deleteSeeds();
});

it('validates a draft, which receives its definitive reference', function () {
    $id = $this->seedProposal();

    $result = $this->callTool(ValidateProposal::class, ['proposal_id' => $id])->assertOk()->json();
    $stored = $this->raw->get("proposals/{$id}");

    expect($result)->toMatchArray(['id' => (string) $id, 'status' => 1, 'ref' => $stored['ref']])
        ->and($stored['status'])->toBe(1)
        ->and($stored['ref'])->not->toStartWith('(PROV')
        ->and($result['date_validation'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/');

    $this->assertNoRawTimestamps($result, 'proposal');
});

it('refuses a proposal that is not a draft, leaving it unchanged', function (string $status) {
    $id = $this->seedProposal($status);
    $before = $this->raw->get("proposals/{$id}");

    $this->callTool(ValidateProposal::class, ['proposal_id' => $id])
        ->assertHasErrors(["is {$status}: only a proposal that is draft can be validated."]);

    $after = $this->raw->get("proposals/{$id}");

    expect([$after['status'], $after['ref']])->toBe([$before['status'], $before['ref']]);
})->with(['validated', 'signed', 'not_signed', 'billed']);

it('refuses a draft without lines', function () {
    $id = $this->seedProposal('draft', []);

    $this->callTool(ValidateProposal::class, ['proposal_id' => $id])
        ->assertHasErrors(["Proposal {$id} has no lines: add at least one before validating it."]);

    expect($this->raw->get("proposals/{$id}")['status'])->toBe(0);
});

it('reports a proposal that does not exist', function () {
    $this->callTool(ValidateProposal::class, ['proposal_id' => 999999999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(ValidateProposal::class, $arguments, $message);
})->with([
    'no identifier' => [[], 'proposal id'],
    'identifier 0' => [['proposal_id' => 0], 'proposal id'],
    'reference' => [['proposal_id' => '(PROV12)'], 'proposal id'],
    'trigger switch' => [['proposal_id' => 1, 'notrigger' => 1], 'Unknown argument(s): notrigger.'],
    'warehouse' => [['proposal_id' => 1, 'idwarehouse' => 1], 'Unknown argument(s): idwarehouse.'],
]);
