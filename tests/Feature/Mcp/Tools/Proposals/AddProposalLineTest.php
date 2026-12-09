<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Proposals\AddProposalLine;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['propal.creer']);
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture('proposal/draft'));
    $this->dolibarr->respond('POST', 'proposals/500/line', 1821);
});

it('publishes its arguments, the content of the line required', function () {
    $schema = DolibarrServer::tools()->definition('add_proposal_line')['inputSchema'];

    expect($schema['required'])->toBe(['proposal_id', 'qty', 'subprice', 'tva_tx'])
        ->and(array_keys($schema['properties']))->toBe(['proposal_id', 'desc', 'qty', 'subprice', 'tva_tx', 'remise_percent', 'product_id', 'product_type', 'rang']);
});

it('appends the line to a draft under the names Dolibarr reads, with the type of its product', function () {
    $this->dolibarr->respond('GET', 'products/210', ['id' => '210', 'type' => '1']);

    DolibarrServer::tool(AddProposalLine::class, ['proposal_id' => 500, 'desc' => 'Hosting', 'qty' => 1, 'subprice' => 3219.71, 'tva_tx' => 22, 'product_id' => 210])
        ->assertOk()
        ->assertSee('{"line_id":1821}');

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'proposals/500', 'data' => []],
        ['method' => 'GET', 'path' => 'products/210', 'data' => []],
        ['method' => 'POST', 'path' => 'proposals/500/line', 'data' => [
            'desc' => 'Hosting', 'qty' => 1, 'subprice' => 3219.71, 'tva_tx' => 22, 'fk_product' => 210, 'product_type' => 1, 'rang' => 3,
        ]],
    ]);
});

it('adds a product line without a description', function () {
    $this->dolibarr->respond('GET', 'products/210', ['id' => '210', 'type' => '0']);

    DolibarrServer::tool(AddProposalLine::class, ['proposal_id' => 500, 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_id' => 210])->assertOk();

    expect($this->dolibarr->calls[2]['data'])->toBe(['desc' => '', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'fk_product' => 210, 'product_type' => 0, 'rang' => 3]);
});

it('ranks the line past both the number of lines and their highest rank', function (array $ranks, int $expected) {
    $draft = $this->dolibarrFixture('proposal/draft');
    $draft['lines'] = array_map(fn(string $rank): array => ['id' => $rank, 'rang' => $rank], $ranks);
    $this->dolibarr->respond('GET', 'proposals/500', $draft);

    DolibarrServer::tool(AddProposalLine::class, ['proposal_id' => 500, 'desc' => 'Design', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_type' => 1])->assertOk();

    expect($this->dolibarr->calls[1]['data']['rang'])->toBe($expected);
})->with([
    'no line' => [[], 1],
    'lines ranked 0' => [['0', '0', '0'], 4],
    'lines ranked in order' => [['1', '2'], 3],
    'ranks with a gap' => [['1', '2', '7'], 8],
]);

it('adds nothing when the product cannot be read', function () {
    $this->dolibarr->respond('GET', 'products/210', new DolibarrApiException('Forbidden', 403));

    DolibarrServer::tool(AddProposalLine::class, ['proposal_id' => 500, 'desc' => 'Hosting', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_id' => 210])
        ->assertHasErrors(['Product 210 does not exist or is not visible to you.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'GET']);
});

it('places the line at the position given', function () {
    DolibarrServer::tool(AddProposalLine::class, ['proposal_id' => 500, 'desc' => 'Design', 'qty' => 2, 'subprice' => 10, 'tva_tx' => 0, 'remise_percent' => 5, 'product_type' => 1, 'rang' => 1])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toBe(['desc' => 'Design', 'qty' => 2, 'subprice' => 10, 'tva_tx' => 0, 'remise_percent' => 5, 'product_type' => 1, 'rang' => 1]);
});

it('refuses a proposal that is not a draft, without adding the line', function () {
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture('proposal/signed'));

    DolibarrServer::tool(AddProposalLine::class, ['proposal_id' => 500, 'desc' => 'Design', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_type' => 1])
        ->assertHasErrors(['Proposal REF-0008 is not a draft (status 2): only a draft can be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(AddProposalLine::class, [...['proposal_id' => 500, 'desc' => 'Design', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_type' => 1], ...$arguments])
        ->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'empty description' => [['desc' => ''], 'desc'],
    'product with a type' => [['product_id' => 210], 'product_type is taken from the product: do not give it with product_id.'],
    'position 0' => [['rang' => 0], 'rang'],
    'total instead of price' => [['total_ht' => 10], 'Unknown argument(s): total_ht.'],
    'product type 2' => [['product_type' => 2], 'The product_type argument must be one of: 0, 1.'],
]);

it('refuses a free line without its description or its type before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(AddProposalLine::class, ['proposal_id' => 500, 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, ...$arguments])
        ->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no description' => [['product_type' => 1], 'A free line needs a description: give desc, or product_id for a product of the catalogue.'],
    'no type' => [['desc' => 'Design'], 'A free line needs its type: give product_type (0 for a product, 1 for a service).'],
]);

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('POST', 'proposals/500/line', new DolibarrApiException('Bad Request: ErrorStockIsNotEnoughToAddProductOnProposal', 400));

    DolibarrServer::tool(AddProposalLine::class, ['proposal_id' => 500, 'desc' => 'Design', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_type' => 1])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 400): Bad Request: ErrorStockIsNotEnoughToAddProductOnProposal']);
});
