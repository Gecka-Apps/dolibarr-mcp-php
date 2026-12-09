<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Proposals\CreateProposal;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['propal.creer', 'societe.client.voir']);
    $this->dolibarr->respond('POST', 'proposals', 500);
});

it('publishes its arguments, the customer and the date required, the lines closed', function () {
    $schema = DolibarrServer::tools()->definition('create_proposal')['inputSchema'];
    $line = $schema['properties']['lines']['items'];

    expect($schema['required'])->toBe(['socid', 'date'])
        ->and(array_keys($schema['properties']))->toBe(['socid', 'date', 'project_id', 'payment_mode_id', 'note_public', 'lines'])
        ->and($line['additionalProperties'])->toBeFalse()
        ->and($line['required'])->toBe(['qty', 'subprice', 'tva_tx'])
        ->and(array_keys($line['properties']))->toBe(['desc', 'qty', 'subprice', 'tva_tx', 'remise_percent', 'product_id', 'product_type']);
});

it('creates the proposal under the names Dolibarr reads, the date as midnight in the server zone', function () {
    $this->dolibarr->respond('GET', 'products/210', ['id' => '210', 'type' => '1']);

    DolibarrServer::tool(CreateProposal::class, [
        'socid' => 19,
        'date' => '2026-12-02',
        'project_id' => 4,
        'payment_mode_id' => 2,
        'note_public' => 'Quote for the new website',
        'lines' => [
            ['desc' => 'Design', 'qty' => 2, 'subprice' => 4567.89, 'tva_tx' => 22, 'remise_percent' => 10, 'product_type' => 1],
            ['desc' => 'Hosting', 'qty' => 1, 'subprice' => 3219.71, 'tva_tx' => 0, 'product_id' => 210],
            ['desc' => 'Support', 'qty' => 0, 'subprice' => 100, 'tva_tx' => 11, 'product_type' => 1],
            ['qty' => 1, 'subprice' => 3219.71, 'tva_tx' => 0, 'product_id' => 210],
        ],
    ])->assertOk()->assertSee('{"id":500}');

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'products/210', 'data' => []],
        ['method' => 'POST', 'path' => 'proposals', 'data' => [
            'socid' => 19,
            'date' => 1796130000,
            'fk_project' => 4,
            'mode_reglement_id' => 2,
            'note_public' => 'Quote for the new website',
            'lines' => [
                ['desc' => 'Design', 'qty' => 2, 'subprice' => 4567.89, 'tva_tx' => 22, 'remise_percent' => 10, 'product_type' => 1, 'rang' => 5],
                ['desc' => 'Hosting', 'qty' => 1, 'subprice' => 3219.71, 'tva_tx' => 0, 'fk_product' => 210, 'product_type' => 1, 'rang' => 6],
                ['desc' => 'Support', 'qty' => 0, 'subprice' => 100, 'tva_tx' => 11, 'product_type' => 1, 'rang' => 7],
                ['desc' => '', 'qty' => 1, 'subprice' => 3219.71, 'tva_tx' => 0, 'fk_product' => 210, 'product_type' => 1, 'rang' => 8],
            ],
        ]],
    ]);
});

it('creates nothing when a product of a line cannot be read', function () {
    $this->dolibarr->respond('GET', 'products/210', new DolibarrApiException('Not Found: Product not found', 404));

    DolibarrServer::tool(CreateProposal::class, [
        'socid' => 19,
        'date' => '2026-12-02',
        'lines' => [['desc' => 'Hosting', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_id' => 210]],
    ])->assertHasErrors(['Product 210 does not exist or is not visible to you.']);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['products/210']);
});

it('refuses a line breaking the line rule, naming it, before calling Dolibarr', function (array $line, string $message) {
    DolibarrServer::tool(CreateProposal::class, [
        'socid' => 19,
        'date' => '2026-12-02',
        'lines' => [
            ['desc' => 'Design', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_type' => 1],
            ['qty' => 1, 'subprice' => 10, 'tva_tx' => 0, ...$line],
        ],
    ])->assertHasErrors(["lines.1: {$message}"]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'free line without type' => [['desc' => 'Support'], 'A free line needs its type: give product_type (0 for a product, 1 for a service).'],
    'free line without description' => [['product_type' => 1], 'A free line needs a description: give desc, or product_id for a product of the catalogue.'],
    'product with a type' => [['product_id' => 210, 'product_type' => 0], 'product_type is taken from the product: do not give it with product_id.'],
]);

it('sends only the customer and the date when nothing else is given', function () {
    DolibarrServer::tool(CreateProposal::class, ['socid' => 19, 'date' => '2026-12-02'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toBe(['socid' => 19, 'date' => 1796130000]);
});

it('reads the third party first for a user who sees only their own third parties, up to 23.0.2', function () {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['propal.creer'], new DolibarrVersion('23.0.2'));
    $this->dolibarr->respond('GET', 'thirdparties/19', ['id' => '162']);

    DolibarrServer::tool(CreateProposal::class, ['socid' => 19, 'date' => '2026-12-02'])->assertOk();

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['thirdparties/19', 'proposals']);
});

it('refuses a third party such a user cannot see', function (int $status) {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['propal.creer'], new DolibarrVersion('22.0.5'));
    $this->dolibarr->respond('GET', 'thirdparties/19', new DolibarrApiException('Forbidden', $status));

    DolibarrServer::tool(CreateProposal::class, ['socid' => 19, 'date' => '2026-12-02'])
        ->assertHasErrors(['Third party 19 does not exist or is not visible to you.']);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['thirdparties/19']);
})->with([403, 404]);

it('leaves the third party check to Dolibarr from 23.0.3 and for a user who sees every third party', function (array $rights, string $version) {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), $rights, new DolibarrVersion($version));

    DolibarrServer::tool(CreateProposal::class, ['socid' => 19, 'date' => '2026-12-02'])->assertOk();

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['proposals']);
})->with([
    'restricted user on 23.0.3' => [['propal.creer'], '23.0.3'],
    'restricted user on 24' => [['propal.creer'], '24.0.4'],
    'unrestricted user on 22' => [['propal.creer', 'societe.client.voir'], '22.0.5'],
]);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(CreateProposal::class, [...['socid' => 19, 'date' => '2026-12-02'], ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'date in another format' => [['date' => '02/12/2026'], 'date'],
    'impossible date' => [['date' => '2026-02-30'], 'date'],
    'customer 0' => [['socid' => 0], 'socid'],
    'customer_id instead of socid' => [['customer_id' => 19], 'Unknown argument(s): customer_id.'],
    'project as a reference' => [['project_id' => 'PJ2607-0001'], 'project id'],
    'line without VAT rate' => [['lines' => [['desc' => 'Design', 'qty' => 1, 'subprice' => 10, 'product_type' => 1]]], 'tva_tx'],
    'line with an unknown field' => [['lines' => [['desc' => 'Design', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_type' => 1, 'total_ht' => 10]]], 'lines.0'],
    'VAT rate above 100' => [['lines' => [['desc' => 'Design', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 220, 'product_type' => 1]]], 'tva_tx'],
    'product type outside the list' => [['lines' => [['desc' => 'Design', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_type' => 9]]], 'product_type'],
    'lines as an object' => [['lines' => ['desc' => 'Design']], 'lines'],
    'unknown argument' => [['fk_projet' => 4], 'Unknown argument(s): fk_projet.'],
]);

it('requires the customer and the date', function (string $missing) {
    $arguments = ['socid' => 19, 'date' => '2026-12-02'];
    unset($arguments[$missing]);

    DolibarrServer::tool(CreateProposal::class, $arguments)->assertHasErrors([$missing]);

    expect($this->dolibarr->calls)->toBe([]);
})->with(['socid', 'date']);

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('POST', 'proposals', new DolibarrApiException('Not Found: Thirdparty with id=19 not found or not allowed', 404));

    DolibarrServer::tool(CreateProposal::class, ['socid' => 19, 'date' => '2026-12-02'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Thirdparty with id=19 not found or not allowed']);
});
