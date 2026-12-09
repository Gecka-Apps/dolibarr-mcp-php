<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Proposals\ValidateProposal;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['propal.creer']);
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture('proposal/draft'));
    $this->dolibarr->respond('POST', 'proposals/500/validate', $this->dolibarrFixture('proposal/validated'));
});

it('validates a draft with lines, without a body, and returns its new reference', function () {
    $proposal = DolibarrServer::tool(ValidateProposal::class, ['proposal_id' => 500])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'proposals/500', 'data' => []],
        ['method' => 'POST', 'path' => 'proposals/500/validate', 'data' => []],
    ])
        ->and($proposal)->toMatchArray(['id' => '500', 'ref' => 'REF-0008', 'status' => 1])
        ->and($proposal['date_validation'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+11:00$/');
});

it('refuses a proposal that is not a draft, which Dolibarr would report as validated', function (string $fixture, string $status) {
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture("proposal/{$fixture}"));

    DolibarrServer::tool(ValidateProposal::class, ['proposal_id' => 500])
        ->assertHasErrors(["Proposal REF-0008 is {$status}: only a proposal that is draft can be validated."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with([['validated', 'validated'], ['signed', 'signed']]);

it('refuses a draft without lines', function () {
    $draft = $this->dolibarrFixture('proposal/draft');
    $draft['lines'] = [];
    $this->dolibarr->respond('GET', 'proposals/500', $draft);

    DolibarrServer::tool(ValidateProposal::class, ['proposal_id' => 500])
        ->assertHasErrors(['Proposal 500 has no lines: add at least one before validating it.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('POST', 'proposals/500/validate', new DolibarrApiException('Internal Server Error: Error when validating Commercial Proposal: ErrorPermissionDenied', 500));

    DolibarrServer::tool(ValidateProposal::class, ['proposal_id' => 500])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 500): Internal Server Error: Error when validating Commercial Proposal: ErrorPermissionDenied']);
});

it('refuses an argument it does not take', function () {
    DolibarrServer::tool(ValidateProposal::class, ['proposal_id' => 500, 'notrigger' => 1])
        ->assertHasErrors(['Unknown argument(s): notrigger.']);

    expect($this->dolibarr->calls)->toBe([]);
});
