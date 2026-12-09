<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Proposals\UpdateProposal;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['propal.creer']);
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture('proposal/draft'));
    $this->dolibarr->respond('PUT', 'proposals/500', $this->dolibarrFixture('proposal/draft'));
});

it('updates a draft under the names Dolibarr reads and returns it in the standard shape', function () {
    $proposal = DolibarrServer::tool(UpdateProposal::class, [
        'proposal_id' => 500,
        'date' => '2026-12-02',
        'project_id' => 4,
        'payment_mode_id' => 2,
        'note_public' => 'Revised quote',
    ])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'proposals/500', 'data' => []],
        ['method' => 'PUT', 'path' => 'proposals/500', 'data' => [
            'date' => 1796130000,
            'fk_project' => 4,
            'mode_reglement_id' => 2,
            'note_public' => 'Revised quote',
        ]],
    ])
        ->and(array_keys($proposal))->toEqualCanonicalizing(array_values(array_intersect(
            ['id', 'ref', 'ref_ext', 'ref_client', 'socid', 'date', 'fin_validite', 'total_ht', 'total_tva', 'total_ttc', 'status', 'fk_project', 'note_public', 'lines', 'date_creation', 'date_validation', 'date_signature', 'date_modification'],
            array_keys($this->dolibarrFixture('proposal/draft')),
        )))
        ->and($proposal['date'])->toBe('2026-12-02');
});

it('sends only the fields given', function () {
    DolibarrServer::tool(UpdateProposal::class, ['proposal_id' => 500, 'note_public' => 'Revised quote'])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toBe(['note_public' => 'Revised quote']);
});

it('refuses a proposal that is not a draft, without updating it', function (string $fixture, string $status) {
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture("proposal/{$fixture}"));

    DolibarrServer::tool(UpdateProposal::class, ['proposal_id' => 500, 'note_public' => 'Revised quote'])
        ->assertHasErrors(['Proposal REF-0008 is not a draft (status ']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with([['validated', 'validated'], ['signed', 'signed']]);

it('refuses a call that changes nothing, without calling Dolibarr', function () {
    DolibarrServer::tool(UpdateProposal::class, ['proposal_id' => 500])
        ->assertHasErrors(['Nothing to change: give at least one of date, project_id, payment_mode_id, note_public.']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(UpdateProposal::class, ['proposal_id' => 500, ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'date in another format' => [['date' => '2026-12-2'], 'date'],
    'project 0' => [['project_id' => 0], 'project id'],
    'empty note' => [['note_public' => ''], 'note public'],
    'status' => [['status' => 1], 'Unknown argument(s): status.'],
    'socid' => [['socid' => 9], 'Unknown argument(s): socid.'],
]);
