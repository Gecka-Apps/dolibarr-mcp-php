<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Proposals\DeleteProposalLine;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_delete' => true]), ['propal.creer']);
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture('proposal/draft'));

    $after = $this->dolibarrFixture('proposal/draft');
    array_shift($after['lines']);
    $this->dolibarr->respond('DELETE', 'proposals/500/lines/1126', $after);
});

it('deletes the line of a draft and echoes it with the proposal as it is afterwards', function () {
    $result = DolibarrServer::tool(DeleteProposalLine::class, ['proposal_id' => 500, 'line_id' => 1126])->assertOk()->json();

    expect(array_map(fn(array $call): string => "{$call['method']} {$call['path']}", $this->dolibarr->calls))
        ->toBe(['GET proposals/500', 'DELETE proposals/500/lines/1126'])
        ->and($result['deleted_line'])->toMatchArray(['id' => '1126', 'description' => 'Description 5', 'qty' => '2'])
        ->and(array_diff(array_keys($result['deleted_line']), EntityDefinition::of('proposal')->lineFields()))->toBe([])
        ->and(array_column($result['proposal']['lines'], 'id'))->toBe(['1127']);
});

it('refuses a line of another proposal, without deleting anything', function () {
    DolibarrServer::tool(DeleteProposalLine::class, ['proposal_id' => 500, 'line_id' => 481])
        ->assertHasErrors(['has no line 481.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses a proposal that is not a draft', function () {
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture('proposal/validated'));

    DolibarrServer::tool(DeleteProposalLine::class, ['proposal_id' => 500, 'line_id' => 1126])
        ->assertHasErrors(['Proposal REF-0008 is not a draft (status 1): only a draft can be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('requires both identifiers', function (array $arguments, string $message) {
    DolibarrServer::tool(DeleteProposalLine::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no line' => [['proposal_id' => 500], 'line id'],
    'no proposal' => [['line_id' => 1126], 'proposal id'],
    'line as text' => [['proposal_id' => 500, 'line_id' => 'first'], 'line id'],
]);
