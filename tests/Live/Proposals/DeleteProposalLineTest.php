<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Proposals\DeleteProposalLine;
use Tests\Live\Proposals\SeedsProposals;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsProposals::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

afterEach(function () {
    $this->deleteSeeds();
});

it('deletes the line, echoes it and returns the proposal with its new totals', function () {
    $id = $this->seedProposal();
    $line = $this->raw->get("proposals/{$id}")['lines'][0];

    $result = $this->callTool(DeleteProposalLine::class, ['proposal_id' => $id, 'line_id' => (int) $line['id']])->assertOk()->json();
    $stored = $this->raw->get("proposals/{$id}");

    expect($result['deleted_line'])->toMatchArray(['id' => $line['id'], 'description' => 'MCP live test line A', 'qty' => '2'])
        ->and(array_diff(array_keys($result['deleted_line']), EntityDefinition::of('proposal')->lineFields()))->toBe([])
        ->and(array_column($result['proposal']['lines'], 'description'))->toBe(['MCP live test line B'])
        ->and((float) $result['proposal']['total_ht'])->toBe(50.0)
        ->and(array_column($stored['lines'], 'desc'))->toBe(['MCP live test line B']);
});

it('refuses a line of another proposal, deleting nothing', function () {
    $id = $this->seedProposal();
    $other = $this->seedProposal();
    $foreign = $this->raw->get("proposals/{$other}")['lines'][0];

    $this->callTool(DeleteProposalLine::class, ['proposal_id' => $id, 'line_id' => (int) $foreign['id']])
        ->assertHasErrors(["has no line {$foreign['id']}."]);

    expect($this->raw->get("proposals/{$other}")['lines'])->toHaveCount(2)
        ->and($this->raw->get("proposals/{$id}")['lines'])->toHaveCount(2);
});

it('refuses a proposal that is not a draft, deleting nothing', function (string $status) {
    $id = $this->seedProposal($status);
    $line = $this->raw->get("proposals/{$id}")['lines'][0];

    $this->callTool(DeleteProposalLine::class, ['proposal_id' => $id, 'line_id' => (int) $line['id']])
        ->assertHasErrors(['is not a draft (status ']);

    expect($this->raw->get("proposals/{$id}")['lines'])->toHaveCount(2);
})->with(['validated', 'signed', 'not_signed', 'billed']);

it('reports a proposal or a line that does not exist', function () {
    $this->callTool(DeleteProposalLine::class, ['proposal_id' => 999999999, 'line_id' => 1])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    $id = $this->seedProposal();

    $this->callTool(DeleteProposalLine::class, ['proposal_id' => $id, 'line_id' => 999999999])
        ->assertHasErrors(['has no line 999999999.']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(DeleteProposalLine::class, $arguments, $message);
})->with([
    'no line' => [['proposal_id' => 1], 'line id'],
    'no proposal' => [['line_id' => 1], 'proposal id'],
    'line 0' => [['proposal_id' => 1, 'line_id' => 0], 'line id'],
    'line as text' => [['proposal_id' => 1, 'line_id' => 'last'], 'line id'],
    'several lines' => [['proposal_id' => 1, 'line_id' => [1, 2]], 'line id'],
    'unknown argument' => [['proposal_id' => 1, 'line_id' => 1, 'all' => true], 'Unknown argument(s): all.'],
]);
