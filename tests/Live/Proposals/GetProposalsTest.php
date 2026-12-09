<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\Entities\Proposal;
use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Proposals\GetProposals;
use Tests\Live\Proposals\SeedsProposals;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsProposals::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

afterEach(function () {
    $this->deleteSeeds();
});

/** Sortable proposal fields holding text. */
const LIVE_GET_PROPOSALS_TEXT_FIELDS = ['ref', 'ref_ext', 'ref_client'];

it('returns a page of proposals in the summary shape, with calendar dates', function () {
    $page = $this->callTool(GetProposals::class)->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0)->toBeLessThanOrEqual(20);

    foreach ($page['items'] as $proposal) {
        expect(array_keys($proposal))->toEqualCanonicalizing(EntityDefinition::of('proposal')->summary())
            ->and($proposal['date'])->toMatch('/^\d{4}-\d{2}-\d{2}$/');
        $this->assertNoRawTimestamps($proposal, 'proposal');
    }
});

it('writes the dates of the configured zone, which matches Dolibarr', function () {
    $dateFields = array_keys(array_filter(EntityDefinition::of('proposal')->dates(), fn(string $kind): bool => $kind === DolibarrDates::DATE));
    $raw = $this->raw->list('proposals', ['limit' => 50, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => implode(',', ['id', ...$dateFields])]);

    expect($raw)->not->toBe([]);

    foreach ($raw as $proposal) {
        $this->assertConfiguredZoneMatches($proposal, $dateFields);
    }
});

it('sorts by every sortable field in both directions', function (string $field, string $order) {
    $page = $this->callTool(GetProposals::class, ['sortfield' => $field, 'sortorder' => $order, 'limit' => 25, 'fields' => "id,{$field}"])
        ->assertOk()
        ->json();

    $kind = match (true) {
        in_array($field, LIVE_GET_PROPOSALS_TEXT_FIELDS, true) => 'text',
        isset(EntityDefinition::of('proposal')->dates()[$field]) => 'date',
        default => 'number',
    };

    expect($page['count'])->toBeGreaterThan(0);
    $this->assertOrdered(array_column($page['items'], $field), $order, $kind, "proposals by {$field}");
})->with(fn(): array => EntityDefinition::of('proposal')->sortFields())->with(['ASC', 'DESC']);

it('filters on every status, alone and for one customer', function () {
    $seeded = [];

    foreach (array_keys(Proposal::STATUS_CODES) as $status) {
        $seeded[$status] = $this->seedProposal($status);
    }

    foreach (Proposal::STATUS_CODES as $status => $code) {
        $all = $this->callTool(GetProposals::class, ['status' => $status, 'limit' => 100, 'sortfield' => 'id', 'sortorder' => 'DESC', 'fields' => 'id,status'])->assertOk()->json();
        $mine = $this->callTool(GetProposals::class, ['status' => $status, 'socid' => $this->seedCustomer(), 'fields' => 'id,status,socid'])->assertOk()->json();

        expect(array_values(array_unique(array_column($all['items'], 'status'))))->toBe([$code], "status {$status}")
            ->and(array_column($all['items'], 'id'))->toContain((string) $seeded[$status])
            ->and($mine['items'])->toBe([['id' => (string) $seeded[$status], 'status' => $code, 'socid' => (string) $this->seedCustomer()]]);
    }

    $everything = $this->callTool(GetProposals::class, ['socid' => $this->seedCustomer(), 'fields' => 'id'])->assertOk()->json();

    expect(array_column($everything['items'], 'id'))->toEqualCanonicalizing(array_map(strval(...), array_values($seeded)));
});

it('keeps a restricted user to their own third parties, a customer filter included', function () {
    $socids = $this->actAsRestrictedUser();
    $mine = $this->seedProposal('draft', null, $socids[0]);
    $foreign = $this->seedProposal();

    $all = $this->callTool(GetProposals::class, ['limit' => 100, 'sortfield' => 'id', 'sortorder' => 'DESC', 'fields' => 'id,socid'])->assertOk()->json();
    $own = $this->callTool(GetProposals::class, ['socid' => $socids[0], 'status' => 'draft', 'fields' => 'id'])->assertOk()->json();

    expect(array_diff(array_unique(array_column($all['items'], 'socid')), array_map(strval(...), $socids)))->toBe([])
        ->and(array_column($all['items'], 'id'))->toContain((string) $mine)->not->toContain((string) $foreign)
        ->and(array_column($own['items'], 'id'))->toContain((string) $mine);

    $this->callTool(GetProposals::class, ['socid' => $this->seedCustomer()])
        ->assertOk()
        ->assertSee('{"count":0,"page":1,"items":[]}');

    expect($this->dolibarr->calls[0]['data'])->not->toHaveKey('thirdparty_ids')
        ->and($this->dolibarr->calls[0]['data']['sqlfilters'])->toBe("(t.fk_soc:=:{$this->seedCustomer()})");
});

it('returns an empty page for a customer without proposals and past the last page', function () {
    $this->callTool(GetProposals::class, ['socid' => $this->seedCustomer()])
        ->assertOk()
        ->assertSee('{"count":0,"page":1,"items":[]}');

    $this->callTool(GetProposals::class, ['page' => 99999, 'status' => 'billed'])
        ->assertOk()
        ->assertSee('{"count":0,"page":99999,"items":[]}');
});

it('returns the lines reduced to the line fields when asked for them', function () {
    $this->seedProposal();

    $page = $this->callTool(GetProposals::class, ['limit' => 10, 'sortfield' => 'id', 'sortorder' => 'DESC', 'fields' => 'id,ref,total_ttc,lines'])
        ->assertOk()
        ->json();

    $lines = array_merge(...array_column($page['items'], 'lines'));

    expect($lines)->not->toBe([]);

    foreach ($lines as $line) {
        expect(array_diff(array_keys($line), EntityDefinition::of('proposal')->lineFields()))->toBe([]);
        $this->assertNoRawTimestamps($line, 'line');
    }
});

it('refuses the fields Dolibarr does not return, naming them', function () {
    $this->callTool(GetProposals::class, ['limit' => 5, 'fields' => 'id,ref,fk_projet,status'])
        ->assertHasErrors(['Unknown field(s): fk_projet.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('refuses invalid paging, sorting and filtering arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetProposals::class, $arguments, $message);
})->with([
    'limit 0' => [['limit' => 0], 'limit'],
    'negative limit' => [['limit' => -1], 'limit'],
    'huge limit' => [['limit' => 5000], 'limit'],
    'page 0' => [['page' => 0], 'page'],
    'overflowing page' => [['page' => PHP_INT_MAX], 'page'],
    'status as a number' => [['status' => 2], 'status'],
    'unknown status' => [['status' => 'open'], 'The status argument must be one of: draft, validated, signed, not_signed, billed.'],
    'SQL column' => [['sortfield' => 't.datep'], 'The sortfield argument must be one of:'],
    'nested field' => [['sortfield' => 'lines'], 'The sortfield argument must be one of:'],
    'lower-case order' => [['sortorder' => 'desc'], 'The sortorder argument must be one of: ASC, DESC.'],
    'customer 0' => [['socid' => 0], 'socid'],
    'customer as a filter expression' => [['socid' => '1) or (t.rowid:>:0'], 'socid'],
    'thirdparty_ids' => [['thirdparty_ids' => '1'], 'Unknown argument(s): thirdparty_ids.'],
    'sqlfilters' => [['sqlfilters' => '(t.rowid:>:0)'], 'Unknown argument(s): sqlfilters.'],
]);
