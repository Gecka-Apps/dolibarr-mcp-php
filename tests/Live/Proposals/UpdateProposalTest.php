<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Mcp\Tools\Proposals\UpdateProposal;
use Carbon\CarbonImmutable;
use Tests\Live\Proposals\SeedsProposals;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsProposals::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

afterEach(function () {
    $this->deleteSeeds();
});

it('updates the header of a draft, its validity end following the new date', function () {
    $id = $this->seedProposal();
    $mode = $this->raw->list('setup/dictionary/payment_types', ['limit' => 1, 'active' => 1])[0];

    $result = $this->callTool(UpdateProposal::class, ['proposal_id' => $id, 'date' => '2026-04-01', 'payment_mode_id' => (int) $mode['id'], 'note_public' => 'MCP live test revised'])
        ->assertOk()
        ->json();
    $stored = $this->raw->get("proposals/{$id}");

    expect($result)->toMatchArray(['id' => (string) $id, 'date' => '2026-04-01', 'note_public' => 'MCP live test revised', 'status' => 0])
        ->and($stored)->toMatchArray(['note_public' => 'MCP live test revised', 'mode_reglement_id' => (string) $mode['id']])
        ->and(CarbonImmutable::createFromTimestamp($stored['date'], app(DolibarrDates::class)->timezone)->format('Y-m-d H:i:s'))->toBe('2026-04-01 00:00:00')
        ->and($stored['fin_validite'])->toBe($stored['date'] + (int) $stored['duree_validite'] * 86400)
        ->and(count($stored['lines']))->toBe(2);

    $this->assertNoRawTimestamps($result, 'proposal');
});

it('keeps the fields left out', function () {
    $id = $this->seedProposal();
    $before = $this->raw->get("proposals/{$id}");

    $this->callTool(UpdateProposal::class, ['proposal_id' => $id, 'note_public' => 'MCP live test note only'])->assertOk();
    $after = $this->raw->get("proposals/{$id}");

    expect($after['date'])->toBe($before['date'])
        ->and($after['socid'])->toBe($before['socid'])
        ->and($after['total_ht'])->toBe($before['total_ht']);
});

it('refuses a proposal that is not a draft, leaving it unchanged', function (string $status) {
    $id = $this->seedProposal($status);

    $this->callTool(UpdateProposal::class, ['proposal_id' => $id, 'note_public' => 'MCP live test refused'])
        ->assertHasErrors(['is not a draft (status ']);

    expect($this->raw->get("proposals/{$id}")['note_public'])->toBe('MCP live test proposals')
        ->and(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with(['validated', 'signed', 'not_signed', 'billed']);

it('reports a proposal that does not exist', function () {
    $this->callTool(UpdateProposal::class, ['proposal_id' => 999999999, 'note_public' => 'MCP live test'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(UpdateProposal::class, ['proposal_id' => 1, ...$arguments], $message);
})->with([
    'nothing to change' => [[], 'Nothing to change'],
    'date as timestamp' => [['date' => 1775000000], 'date'],
    'date in another format' => [['date' => '01/04/2026'], 'date'],
    'project as text' => [['project_id' => 'none'], 'project id'],
    'payment mode 0' => [['payment_mode_id' => 0], 'payment mode id'],
    'empty note' => [['note_public' => ''], 'note public'],
    'status' => [['status' => 2], 'Unknown argument(s): status.'],
    'customer' => [['customer_id' => 1], 'Unknown argument(s): customer_id.'],
    'lines' => [['lines' => []], 'Unknown argument(s): lines.'],
]);
