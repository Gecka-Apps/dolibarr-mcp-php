<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Proposals\UpdateProposalLine;
use Tests\Live\Proposals\SeedsProposals;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsProposals::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

afterEach(function () {
    $this->deleteSeeds();
});

/** Fields of a stored line compared before and after an update. */
const LIVE_UPDATE_PROPOSAL_LINE_FIELDS = [
    'desc', 'qty', 'subprice', 'remise_percent', 'tva_tx', 'vat_src_code', 'localtax1_tx', 'localtax2_tx',
    'info_bits', 'special_code', 'fk_parent_line', 'fk_fournprice', 'pa_ht', 'label', 'product_type',
    'date_start', 'date_end', 'fk_unit', 'multicurrency_subprice', 'rang', 'fk_product',
];

it('changes the given field and keeps every other field of the line', function () {
    $id = $this->seedProposal('draft', [
        ['desc' => 'MCP live test dated', 'qty' => 2, 'subprice' => 100, 'tva_tx' => 0, 'remise_percent' => 5, 'product_type' => 1, 'pa_ht' => 40, 'label' => 'MCP live test label', 'date_start' => 1775000000, 'date_end' => 1776000000],
        ['desc' => 'MCP live test other', 'qty' => 1, 'subprice' => 50, 'tva_tx' => 0],
    ]);
    $before = $this->raw->get("proposals/{$id}")['lines'][0];

    $result = $this->callTool(UpdateProposalLine::class, ['proposal_id' => $id, 'line_id' => (int) $before['id'], 'qty' => 4])->assertOk()->json();
    $after = collect($this->raw->get("proposals/{$id}")['lines'])->firstWhere('id', $before['id']);

    expect($after['qty'])->toBe('4')
        ->and(array_intersect_key($after, array_flip(LIVE_UPDATE_PROPOSAL_LINE_FIELDS)))
        ->toBe([...array_intersect_key($before, array_flip(LIVE_UPDATE_PROPOSAL_LINE_FIELDS)), 'qty' => '4'])
        ->and((float) $after['total_ht'])->toBe(380.0)
        ->and($result['id'])->toBe((string) $id);

    $this->assertNoRawTimestamps($result, 'proposal');
});

it('recomputes the currency price from a new price', function () {
    $id = $this->seedProposal();
    $line = $this->raw->get("proposals/{$id}")['lines'][0];

    $this->callTool(UpdateProposalLine::class, ['proposal_id' => $id, 'line_id' => (int) $line['id'], 'subprice' => 250, 'tva_tx' => 0])->assertOk();
    $after = collect($this->raw->get("proposals/{$id}")['lines'])->firstWhere('id', $line['id']);

    expect((float) $after['subprice'])->toBe(250.0)
        ->and((float) $after['multicurrency_subprice'])->toBe(250.0 * (float) $this->raw->get("proposals/{$id}")['multicurrency_tx'])
        ->and((float) $after['total_ht'])->toBe(500.0);
});

it('changes every field it offers', function () {
    $id = $this->seedProposal();
    $line = $this->raw->get("proposals/{$id}")['lines'][0];

    $this->callTool(UpdateProposalLine::class, [
        'proposal_id' => $id,
        'line_id' => (int) $line['id'],
        'desc' => 'MCP live test changed',
        'qty' => 3,
        'subprice' => 20,
        'tva_tx' => 0,
        'remise_percent' => 10,
        'product_type' => 1,
    ])->assertOk();
    $after = collect($this->raw->get("proposals/{$id}")['lines'])->firstWhere('id', $line['id']);

    expect($after)->toMatchArray(['desc' => 'MCP live test changed', 'qty' => '3', 'remise_percent' => '10', 'product_type' => '1'])
        ->and((float) $after['total_ht'])->toBe(54.0);
});

it('refuses a new type on a line of a catalogue product, changing nothing', function () {
    $service = $this->raw->list('products', ['limit' => 1, 'mode' => 2, 'properties' => 'id'])[0];
    $id = $this->seedProposal(lines: [['desc' => 'MCP live test service', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'fk_product' => (int) $service['id'], 'product_type' => 1]]);
    $line = $this->raw->get("proposals/{$id}")['lines'][0];

    $this->callTool(UpdateProposalLine::class, ['proposal_id' => $id, 'line_id' => (int) $line['id'], 'product_type' => 0])
        ->assertHasErrors(["The line {$line['id']} is a catalogue product, whose type cannot be changed."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET'])
        ->and($this->raw->get("proposals/{$id}")['lines'][0])->toBe($line);
});

it('refuses a line of another proposal, changing neither', function () {
    $id = $this->seedProposal();
    $other = $this->seedProposal();
    $foreign = $this->raw->get("proposals/{$other}")['lines'][0];

    $this->callTool(UpdateProposalLine::class, ['proposal_id' => $id, 'line_id' => (int) $foreign['id'], 'qty' => 9])
        ->assertHasErrors(["has no line {$foreign['id']}."]);

    expect($this->raw->get("proposals/{$other}")['lines'][0]['qty'])->toBe($foreign['qty']);
});

it('refuses a proposal that is not a draft', function (string $status) {
    $id = $this->seedProposal($status);
    $line = $this->raw->get("proposals/{$id}")['lines'][0];

    $this->callTool(UpdateProposalLine::class, ['proposal_id' => $id, 'line_id' => (int) $line['id'], 'qty' => 9])
        ->assertHasErrors(['is not a draft (status ']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with(['validated', 'signed', 'not_signed', 'billed']);

it('reports a proposal or a line that does not exist', function () {
    $this->callTool(UpdateProposalLine::class, ['proposal_id' => 999999999, 'line_id' => 1, 'qty' => 1])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    $id = $this->seedProposal();

    $this->callTool(UpdateProposalLine::class, ['proposal_id' => $id, 'line_id' => 999999999, 'qty' => 1])
        ->assertHasErrors(['has no line 999999999.']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(UpdateProposalLine::class, ['proposal_id' => 1, 'line_id' => 1, ...$arguments], $message);
})->with([
    'nothing to change' => [[], 'Nothing to change'],
    'no line' => [['line_id' => null, 'qty' => 1], 'line id'],
    'line 0' => [['line_id' => 0, 'qty' => 1], 'line id'],
    'empty description' => [['desc' => ''], 'desc'],
    'quantity as text' => [['qty' => 'three'], 'qty'],
    'negative VAT rate' => [['tva_tx' => -2], 'tva tx'],
    'discount above 100' => [['remise_percent' => 120], 'remise percent'],
    'product type 9' => [['product_type' => 9], 'The product_type argument must be one of: 0, 1.'],
    'product change' => [['product_id' => 2], 'Unknown argument(s): product_id.'],
    'position' => [['rang' => 2], 'Unknown argument(s): rang.'],
]);
