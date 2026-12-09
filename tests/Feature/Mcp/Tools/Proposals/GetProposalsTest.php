<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Proposals\GetProposals;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['propal.lire', 'societe.client.voir']);
    $this->dolibarr->respond('GET', 'proposals', $this->dolibarrFixture('proposal/list'));
});

it('publishes its arguments, the status and the sort fields as enumerations', function () {
    $schema = DolibarrServer::tools()->definition('get_proposals')['inputSchema'];

    expect(array_keys($schema['properties']))->toBe(['limit', 'page', 'fields', 'sortfield', 'sortorder', 'status', 'socid'])
        ->and($schema['properties']['status']['enum'])->toBe(['draft', 'validated', 'signed', 'not_signed', 'billed'])
        ->and($schema['properties']['sortfield']['enum'])->toBe(EntityDefinition::of('proposal')->sortFields());
});

it('asks for the summary fields of the first page, sorted by id', function () {
    $page = DolibarrServer::tool(GetProposals::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'proposals',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => 'id,ref,socid,date,fin_validite,total_ht,total_ttc,status',
        ],
    ]])
        ->and($page['count'])->toBe(3)
        ->and($page['items'][0])->toBe([
            'id' => '160',
            'ref' => 'REF-0001',
            'status' => 2,
            'total_ht' => '2088.87000000',
            'total_ttc' => '2088.87000000',
            'socid' => '76',
            'date' => '2026-03-24',
            'fin_validite' => '2026-04-08T12:00:00+11:00',
        ]);
});

it('filters on a status and a customer with criteria built from validated values', function (array $arguments, string $filter) {
    DolibarrServer::tool(GetProposals::class, $arguments)->assertOk();

    expect($this->dolibarr->calls[0]['data']['sqlfilters'])->toBe($filter)
        ->and($this->dolibarr->calls[0]['data'])->not->toHaveKey('thirdparty_ids');
})->with([
    'draft' => [['status' => 'draft'], '(t.fk_statut:=:0)'],
    'validated' => [['status' => 'validated'], '(t.fk_statut:=:1)'],
    'signed' => [['status' => 'signed'], '(t.fk_statut:=:2)'],
    'not signed' => [['status' => 'not_signed'], '(t.fk_statut:=:3)'],
    'billed' => [['status' => 'billed'], '(t.fk_statut:=:4)'],
    'customer' => [['socid' => 9], '(t.fk_soc:=:9)'],
    'both' => [['status' => 'signed', 'socid' => 9], '(t.fk_statut:=:2) and (t.fk_soc:=:9)'],
]);

it('never sends thirdparty_ids, which would lift the restriction of a user seeing only their own third parties', function () {
    $this->actAsMcpUser($this->mcpUser(), ['propal.lire']);

    DolibarrServer::tool(GetProposals::class, ['socid' => 9])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->not->toHaveKey('thirdparty_ids')
        ->and($this->dolibarr->calls[0]['data']['sqlfilters'])->toBe('(t.fk_soc:=:9)');
});

it('maps a sort field to its column and pages from 1', function () {
    DolibarrServer::tool(GetProposals::class, ['sortfield' => 'date', 'sortorder' => 'DESC', 'page' => 3, 'limit' => 5])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['limit' => 5, 'page' => 2, 'sortfield' => 't.datep', 'sortorder' => 'DESC']);
});

it('returns the lines reduced to the line fields when asked for them', function () {
    $this->dolibarr->respond('GET', 'proposals', $this->dolibarrFixture('proposal/list-with-lines'));

    $page = DolibarrServer::tool(GetProposals::class, ['fields' => 'id,ref,total_ttc,lines'])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data']['properties'])->toBe('id,ref,total_ttc,lines');

    foreach ($page['items'] as $proposal) {
        expect(array_keys($proposal))->toEqualCanonicalizing(['id', 'ref', 'total_ttc', 'lines']);

        foreach ($proposal['lines'] as $line) {
            expect(array_diff(array_keys($line), EntityDefinition::of('proposal')->lineFields()))->toBe([]);
        }
    }
});

it('refuses what the list cannot filter or sort by before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(GetProposals::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'status code instead of name' => [['status' => 2], 'status'],
    'unknown status' => [['status' => 'open'], 'The status argument must be one of: draft, validated, signed, not_signed, billed.'],
    'SQL column as sort field' => [['sortfield' => 't.datep'], 'The sortfield argument must be one of:'],
    'customer 0' => [['socid' => 0], 'socid'],
    'customer as text' => [['socid' => '9) or (1:=:1'], 'socid'],
    'unknown argument' => [['thirdparty_ids' => '9'], 'Unknown argument(s): thirdparty_ids.'],
]);

it('returns an empty page when nothing matches', function () {
    $this->dolibarr->respond('GET', 'proposals', []);

    DolibarrServer::tool(GetProposals::class, ['status' => 'billed'])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
});

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('GET', 'proposals', new DolibarrApiException('Forbidden', 403));

    DolibarrServer::tool(GetProposals::class)->assertHasErrors(['Dolibarr refused the request (HTTP 403): Forbidden']);
});
