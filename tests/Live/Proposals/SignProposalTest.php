<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Proposals\SignProposal;
use Tests\Live\Proposals\SeedsProposals;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsProposals::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

afterEach(function () {
    $this->deleteSeeds();
});

it('closes a validated proposal with the outcome given, appending the notes', function (string $outcome, int $status) {
    $id = $this->seedProposal('validated');

    $result = $this->callTool(SignProposal::class, [
        'proposal_id' => $id,
        'outcome' => $outcome,
        'note_private' => 'MCP live test private',
        'note_public' => 'MCP live test public',
    ])->assertOk()->json();
    $stored = $this->raw->get("proposals/{$id}");

    expect($result)->toMatchArray(['id' => (string) $id, 'status' => $status])
        ->and($stored['status'])->toBe($status)
        ->and($stored['note_public'])->toStartWith('MCP live test proposals')->toEndWith('MCP live test public')
        ->and($stored['note_private'])->toEndWith('MCP live test private');

    $this->assertNoRawTimestamps($result, 'proposal');
})->with([['signed', 2], ['not_signed', 3]]);

it('marks the third party as a customer when the proposal is signed', function () {
    $id = $this->seedProposal('validated');

    $this->callTool(SignProposal::class, ['proposal_id' => $id, 'outcome' => 'signed'])->assertOk();

    expect($this->raw->get("thirdparties/{$this->seedCustomer()}")['client'])->toBeIn(['1', '3']);
});

it('refuses a proposal that is not validated, leaving it unchanged', function (string $status) {
    $id = $this->seedProposal($status);
    $before = $this->raw->get("proposals/{$id}")['status'];

    $this->callTool(SignProposal::class, ['proposal_id' => $id, 'outcome' => 'signed'])
        ->assertHasErrors(["is {$status}: only a proposal that is validated can be signed or refused."]);

    expect($this->raw->get("proposals/{$id}")['status'])->toBe($before);
})->with(['draft', 'signed', 'not_signed', 'billed']);

it('reports a proposal that does not exist', function () {
    $this->callTool(SignProposal::class, ['proposal_id' => 999999999, 'outcome' => 'not_signed'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(SignProposal::class, ['proposal_id' => 1, ...$arguments], $message);
})->with([
    'no outcome' => [[], 'outcome'],
    'status code' => [['outcome' => 2], 'The outcome argument must be one of: signed, not_signed.'],
    'accepted' => [['outcome' => 'accepted'], 'The outcome argument must be one of: signed, not_signed.'],
    'billed' => [['outcome' => 'billed'], 'The outcome argument must be one of: signed, not_signed.'],
    'empty note' => [['outcome' => 'signed', 'note_private' => ''], 'note private'],
    'note as a list' => [['outcome' => 'signed', 'note_public' => ['a']], 'note public'],
    'Python note' => [['outcome' => 'signed', 'note' => 'x'], 'Unknown argument(s): note.'],
]);
