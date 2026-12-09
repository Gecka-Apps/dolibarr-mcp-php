<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Proposals\GetProposalById;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['propal.lire']);
    $this->dolibarr->respond('GET', 'proposals/158', $this->dolibarrFixture('proposal/detail'));
});

it('reads the proposal with its lines in a single call', function () {
    $proposal = DolibarrServer::tool(GetProposalById::class, ['proposal_id' => 158])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => 'proposals/158', 'data' => []]])
        ->and($proposal)->toMatchArray(['id' => '158', 'ref' => 'REF-0003', 'status' => 1, 'socid' => '162', 'note_private' => ''])
        ->and($proposal)->toHaveKey('fk_project')
        ->and($proposal['lines'])->toHaveCount(2);
});

it('writes calendar dates in the zone of the Dolibarr server and date-times with its offset', function () {
    $proposal = DolibarrServer::tool(GetProposalById::class, ['proposal_id' => 158])->json();

    expect($proposal)->toMatchArray([
        'date' => '2026-02-11',
        'datep' => '2026-02-11',
        'fin_validite' => '2026-02-26T17:03:40+11:00',
        'delivery_date' => null,
    ])
        ->and($proposal['date_creation'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+11:00$/')
        ->and($proposal['date_validation'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+11:00$/');
});

it('reduces the lines to the line fields, even when they are named', function (?string $fields) {
    $proposal = DolibarrServer::tool(GetProposalById::class, array_filter(['proposal_id' => 158, 'fields' => $fields]))->json();

    foreach ($proposal['lines'] as $line) {
        expect(array_keys($line))->toEqualCanonicalizing(EntityDefinition::of('proposal')->lineFields());
    }
})->with([null, 'id,lines']);

it('returns only the named fields', function () {
    DolibarrServer::tool(GetProposalById::class, ['proposal_id' => 158, 'fields' => 'id, ref ,status'])
        ->assertOk()
        ->assertSee('{"id":"158","ref":"REF-0003","status":1}');
});

it('refuses a field the proposal does not have', function () {
    DolibarrServer::tool(GetProposalById::class, ['proposal_id' => 158, 'fields' => 'id,fk_projet'])
        ->assertHasErrors(['Unknown field(s): fk_projet.']);
});

it('refuses an invalid identifier before calling Dolibarr', function (mixed $id) {
    DolibarrServer::tool(GetProposalById::class, ['proposal_id' => $id])->assertHasErrors(['proposal id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([0, -3, 'PR2608-0042', 1.5]);

it('turns an unknown proposal into an error result', function () {
    $this->dolibarr->respond('GET', 'proposals/404', new DolibarrApiException('Not Found: Commercial Proposal not found', 404));

    DolibarrServer::tool(GetProposalById::class, ['proposal_id' => 404])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Commercial Proposal not found']);
});
