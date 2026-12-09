<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Proposals\SignProposal;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['propal.creer']);
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture('proposal/validated'));
    $this->dolibarr->respond('POST', 'proposals/500/close', $this->dolibarrFixture('proposal/signed'));
});

it('closes a validated proposal with the status of the outcome', function (string $outcome, int $status) {
    DolibarrServer::tool(SignProposal::class, ['proposal_id' => 500, 'outcome' => $outcome])->assertOk();

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'proposals/500', 'data' => []],
        ['method' => 'POST', 'path' => 'proposals/500/close', 'data' => ['status' => $status]],
    ]);
})->with([['signed', 2], ['not_signed', 3]]);

it('appends the notes given and returns the closed proposal', function () {
    $proposal = DolibarrServer::tool(SignProposal::class, [
        'proposal_id' => 500,
        'outcome' => 'signed',
        'note_private' => 'Signed by phone',
        'note_public' => 'Accepted on 2026-12-02',
    ])->assertOk()->json();

    expect($this->dolibarr->calls[1]['data'])->toBe(['status' => 2, 'note_private' => 'Signed by phone', 'note_public' => 'Accepted on 2026-12-02'])
        ->and($proposal)->toMatchArray(['id' => '500', 'status' => 2])
        ->and($proposal['date_signature'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+11:00$/');
});

it('refuses a proposal that is not validated, which Dolibarr would close anyway', function (string $fixture, string $status, string $ref) {
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture("proposal/{$fixture}"));

    DolibarrServer::tool(SignProposal::class, ['proposal_id' => 500, 'outcome' => 'signed'])
        ->assertHasErrors(["Proposal {$ref} is {$status}: only a proposal that is validated can be signed or refused."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with([['draft', 'draft', 'REF-0007'], ['signed', 'signed', 'REF-0008']]);

it('refuses an outcome outside the list before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(SignProposal::class, ['proposal_id' => 500, ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no outcome' => [[], 'outcome'],
    'status code' => [['outcome' => 2], 'The outcome argument must be one of: signed, not_signed.'],
    'billed' => [['outcome' => 'billed'], 'The outcome argument must be one of: signed, not_signed.'],
    'Python note argument' => [['outcome' => 'signed', 'note' => 'x'], 'Unknown argument(s): note.'],
]);
