<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Proposals\UpdateProposalLine;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['propal.creer']);
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture('proposal/draft'));
    $this->dolibarr->respond('PUT', 'proposals/500/lines/1126', $this->dolibarrFixture('proposal/line-updated'));
});

/** Fields of the current line the update carries, read from the draft fixture. */
const UPDATE_PROPOSAL_LINE_CARRIED = [
    'desc' => 'Desc 5',
    'subprice' => '3039.94000000',
    'qty' => '2',
    'remise_percent' => '0',
    'tva_tx' => '0.000',
    'localtax1_tx' => '0.000',
    'localtax2_tx' => '0.000',
    'info_bits' => '0',
    'special_code' => '0',
    'pa_ht' => '0.00000000',
    'product_type' => '0',
    'date_start' => null,
    'date_end' => null,
    'array_options' => ['options_cdav_duration' => null],
    'multicurrency_subprice' => '3039.94000000',
    'rang' => '0',
    'fk_parent_line' => null,
    'fk_fournprice' => null,
    'label' => null,
    'fk_unit' => null,
];

it('sends back every field of the current line with the change, and returns the proposal', function () {
    $proposal = DolibarrServer::tool(UpdateProposalLine::class, ['proposal_id' => 500, 'line_id' => 1126, 'qty' => 3])->assertOk()->json();

    expect($this->dolibarr->calls)->toHaveCount(2)
        ->and($this->dolibarr->calls[1]['method'])->toBe('PUT')
        ->and($this->dolibarr->calls[1]['path'])->toBe('proposals/500/lines/1126')
        ->and($this->dolibarr->calls[1]['data'])->toEqual(['price_base_type' => 'HT', ...UPDATE_PROPOSAL_LINE_CARRIED, 'qty' => 3])
        ->and($proposal['lines'][0]['qty'])->toBe('3')
        ->and($proposal)->toHaveKeys(['id', 'ref', 'total_ttc', 'status']);
});

it('lets Dolibarr derive the currency price from a new price', function () {
    DolibarrServer::tool(UpdateProposalLine::class, ['proposal_id' => 500, 'line_id' => 1126, 'subprice' => 120.5])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toMatchArray(['subprice' => 120.5, 'multicurrency_subprice' => 0]);
});

it('keeps the VAT code of the line with its rate, unless the rate changes', function (array $change, string $rate) {
    $draft = $this->dolibarrFixture('proposal/draft');
    $draft['lines'][0]['vat_src_code'] = 'TGC';
    $this->dolibarr->respond('GET', 'proposals/500', $draft);

    DolibarrServer::tool(UpdateProposalLine::class, ['proposal_id' => 500, 'line_id' => 1126, ...$change])->assertOk();

    expect($this->dolibarr->calls[1]['data']['tva_tx'])->toEqual($rate);
})->with([
    'rate kept' => [['desc' => 'Design'], '0.000 (TGC)'],
    'rate changed' => [['tva_tx' => 22], '22'],
]);

it('changes the type of a free line', function () {
    DolibarrServer::tool(UpdateProposalLine::class, ['proposal_id' => 500, 'line_id' => 1126, 'product_type' => 1])->assertOk();

    expect($this->dolibarr->calls[1]['data']['product_type'])->toBe(1);
});

it('refuses a new type on a line of a catalogue product', function () {
    $draft = $this->dolibarrFixture('proposal/draft');
    $draft['lines'][0]['fk_product'] = '210';
    $this->dolibarr->respond('GET', 'proposals/500', $draft);

    DolibarrServer::tool(UpdateProposalLine::class, ['proposal_id' => 500, 'line_id' => 1126, 'product_type' => 1])
        ->assertHasErrors(['The line 1126 is a catalogue product, whose type cannot be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses a line of another proposal, without updating it', function () {
    DolibarrServer::tool(UpdateProposalLine::class, ['proposal_id' => 500, 'line_id' => 481, 'qty' => 3])
        ->assertHasErrors(['has no line 481.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses a proposal that is not a draft', function () {
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture('proposal/validated'));

    DolibarrServer::tool(UpdateProposalLine::class, ['proposal_id' => 500, 'line_id' => 1126, 'qty' => 3])
        ->assertHasErrors(['Proposal REF-0008 is not a draft (status 1): only a draft can be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses a call that changes nothing, without calling Dolibarr', function () {
    DolibarrServer::tool(UpdateProposalLine::class, ['proposal_id' => 500, 'line_id' => 1126])
        ->assertHasErrors(['Nothing to change: give at least one of desc, qty, subprice, tva_tx, remise_percent, product_type.']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(UpdateProposalLine::class, ['proposal_id' => 500, 'line_id' => 1126, ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'product change' => [['product_id' => 210], 'Unknown argument(s): product_id.'],
    'discount above 100' => [['remise_percent' => 150], 'remise percent'],
    'negative VAT rate' => [['tva_tx' => -1], 'tva tx'],
    'quantity as text' => [['qty' => 'two'], 'qty'],
    'line 0' => [['line_id' => 0, 'qty' => 1], 'line id'],
]);
