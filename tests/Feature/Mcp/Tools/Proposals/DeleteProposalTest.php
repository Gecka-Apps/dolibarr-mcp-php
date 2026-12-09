<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Proposals\DeleteProposal;
use Tests\Feature\Mcp\Support\FakeDolibarrClient;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();

    // The proposal is read twice, before and after the deletion: each
    // queued answer is given once, in order.
    $this->dolibarr = new class extends FakeDolibarrClient {
        /** @var array<string, list<mixed>> */
        public array $queue = [];

        protected function call(string $method, string $path, array $data): mixed
        {
            if (($this->queue["{$method} {$path}"] ?? []) === []) {
                return parent::call($method, $path, $data);
            }

            $this->calls[] = ['method' => $method, 'path' => $path, 'data' => $data];
            $response = array_shift($this->queue["{$method} {$path}"]);

            if ($response instanceof Throwable) {
                throw $response;
            }

            return $response;
        }
    };

    $this->actAsMcpUser($this->mcpUser(['can_delete' => true]), ['propal.supprimer']);
    $this->dolibarr->respond('DELETE', 'proposals/500', ['success' => ['code' => 200, 'message' => 'Commercial Proposal deleted']]);
});

it('deletes the proposal and checks it is gone', function () {
    $this->dolibarr->queue['GET proposals/500'] = [
        $this->dolibarrFixture('proposal/signed'),
        new DolibarrApiException('Not Found: Commercial Proposal not found', 404),
    ];

    DolibarrServer::tool(DeleteProposal::class, ['proposal_id' => 500])
        ->assertOk()
        ->assertSee('"deleted":{"id":"500","ref":"REF-0008"');

    expect(array_map(fn(array $call): string => "{$call['method']} {$call['path']}", $this->dolibarr->calls))
        ->toBe(['GET proposals/500', 'DELETE proposals/500', 'GET proposals/500']);
});

it('reports a deletion Dolibarr claims but did not do', function () {
    $this->dolibarr->queue['GET proposals/500'] = [$this->dolibarrFixture('proposal/signed'), $this->dolibarrFixture('proposal/signed')];

    DolibarrServer::tool(DeleteProposal::class, ['proposal_id' => 500])
        ->assertHasErrors(['Dolibarr answered that proposal 500 was deleted, but it still exists: nothing was deleted.']);
});

it('deletes nothing when the proposal cannot be read', function () {
    $this->dolibarr->queue['GET proposals/500'] = [new DolibarrApiException('Forbidden: Access not allowed for login test', 403)];

    DolibarrServer::tool(DeleteProposal::class, ['proposal_id' => 500])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 403): Forbidden: Access not allowed for login test']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an invalid identifier before calling Dolibarr', function (mixed $id) {
    DolibarrServer::tool(DeleteProposal::class, ['proposal_id' => $id])->assertHasErrors(['proposal id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([0, 'REF-0008', null]);
