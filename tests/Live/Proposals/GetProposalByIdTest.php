<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Proposals\GetProposalById;
use Tests\Live\Proposals\SeedsProposals;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsProposals::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

afterEach(function () {
    $this->deleteSeeds();
});

it('returns the whole proposal with its lines reduced and its dates formatted', function () {
    $id = $this->seedProposal('validated');

    $proposal = $this->callTool(GetProposalById::class, ['proposal_id' => $id])->assertOk()->json();

    expect($this->dolibarr->calls)->toHaveCount(1)
        ->and($proposal)->toMatchArray(['id' => (string) $id, 'status' => 1, 'socid' => (string) $this->seedCustomer(), 'note_public' => 'MCP live test proposals'])
        ->and($proposal)->toHaveKeys(['ref', 'fk_project', 'note_private', 'fin_validite', 'date_validation', 'total_ttc'])
        ->and($proposal['date'])->toBe(app(DolibarrDates::class)->today()->format('Y-m-d'))
        ->and(array_column($proposal['lines'], 'description'))->toBe(['MCP live test line A', 'MCP live test line B']);

    foreach ($proposal['lines'] as $line) {
        expect(array_keys($line))->toEqualCanonicalizing(EntityDefinition::of('proposal')->lineFields());
    }

    $this->assertNoRawTimestamps($proposal, 'proposal');
});

it('returns only the named fields', function () {
    $id = $this->seedProposal();

    $this->callTool(GetProposalById::class, ['proposal_id' => $id, 'fields' => 'id,status,fk_project'])
        ->assertOk()
        ->assertSee(sprintf('{"id":"%d","fk_project":null,"status":0}', $id));
});

it('refuses a field the proposal does not have, naming it', function () {
    $id = $this->seedProposal();

    $this->callTool(GetProposalById::class, ['proposal_id' => $id, 'fields' => 'id,fk_projet,line_count'])
        ->assertHasErrors(['Unknown field(s): fk_projet, line_count.']);
});

it('lets a restricted user read the proposals of their own third parties only', function () {
    $socids = $this->actAsRestrictedUser();
    $mine = $this->seedProposal('draft', null, $socids[0]);
    $foreign = $this->seedProposal();

    $this->callTool(GetProposalById::class, ['proposal_id' => $mine, 'fields' => 'id'])->assertOk()->assertSee("{\"id\":\"{$mine}\"}");
    $this->callTool(GetProposalById::class, ['proposal_id' => $foreign])->assertHasErrors(['Dolibarr refused the request (HTTP 403)']);
});

it('reports a proposal that does not exist', function () {
    $this->callTool(GetProposalById::class, ['proposal_id' => 999999999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses an invalid identifier before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetProposalById::class, $arguments, $message);
})->with([
    'no identifier' => [[], 'proposal id'],
    'identifier 0' => [['proposal_id' => 0], 'proposal id'],
    'negative identifier' => [['proposal_id' => -1], 'proposal id'],
    'reference' => [['proposal_id' => 'PR2608-0042'], 'proposal id'],
    'decimal' => [['proposal_id' => 1.5], 'proposal id'],
    'unknown argument' => [['proposal_id' => 1, 'ref' => 'PR2608-0042'], 'Unknown argument(s): ref.'],
]);
