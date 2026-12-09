<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Proposals\CreateProposal;
use Carbon\CarbonImmutable;
use Tests\Live\Proposals\SeedsProposals;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsProposals::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    // Create a proposal through the tool, remember it for deletion and
    // return it as Dolibarr stored it.
    $this->create = function (array $arguments): array {
        $result = $this->callTool(CreateProposal::class, ['socid' => $this->seedCustomer(), ...$arguments])->assertOk()->json();

        expect($result['id'])->toBeInt();
        $this->track('proposals', $result['id']);

        return $this->raw->get("proposals/{$result['id']}");
    };
});

afterEach(function () {
    $this->deleteSeeds();
});

it('creates a draft on the date given, its validity end following the configured duration', function () {
    $stored = ($this->create)(['date' => '2026-03-15', 'note_public' => 'MCP live test create']);
    $zone = app(DolibarrDates::class)->timezone;
    $date = CarbonImmutable::createFromTimestamp($stored['date'], $zone);

    expect($stored)->toMatchArray(['status' => 0, 'socid' => (string) $this->seedCustomer(), 'note_public' => 'MCP live test create', 'fk_project' => null])
        ->and($stored['ref'])->toStartWith('(PROV')
        ->and($stored['lines'])->toBe([])
        ->and($date->format('Y-m-d H:i:s'))->toBe('2026-03-15 00:00:00')
        ->and($stored['fin_validite'])->toBe($stored['date'] + (int) $stored['duree_validite'] * 86400);
});

it('creates the lines given, in order, under the names Dolibarr reads', function () {
    $product = $this->raw->list('products', ['limit' => 1, 'mode' => 2, 'properties' => 'id,type'])[0] ?? null;

    expect($product)->not->toBeNull('No service on this instance.');

    $stored = ($this->create)([
        'date' => app(DolibarrDates::class)->today()->format('Y-m-d'),
        'lines' => [
            ['desc' => 'MCP live test design', 'qty' => 2, 'subprice' => 1000, 'tva_tx' => 0, 'remise_percent' => 10, 'product_type' => 0],
            ['desc' => 'MCP live test service', 'qty' => 1, 'subprice' => 500, 'tva_tx' => 0, 'product_id' => (int) $product['id']],
            ['desc' => 'MCP live test option', 'qty' => 0, 'subprice' => 300, 'tva_tx' => 0, 'product_type' => 1],
            ['qty' => 1, 'subprice' => 100, 'tva_tx' => 0, 'product_id' => (int) $product['id']],
        ],
    ]);

    expect(array_column($stored['lines'], 'desc'))->toBe(['MCP live test design', 'MCP live test service', 'MCP live test option', ''])
        ->and(array_column($stored['lines'], 'rang'))->toBe(['5', '6', '7', '8'])
        ->and($stored['lines'][0])->toMatchArray(['qty' => '2', 'remise_percent' => '10', 'product_type' => '0'])
        ->and((float) $stored['lines'][0]['total_ht'])->toBe(1800.0)
        ->and($stored['lines'][1])->toMatchArray(['fk_product' => (string) $product['id'], 'product_type' => '1'])
        ->and($stored['lines'][2])->toMatchArray(['qty' => '0', 'special_code' => '3', 'product_type' => '1'])
        ->and($stored['lines'][3])->toMatchArray(['fk_product' => (string) $product['id'], 'product_type' => '1'])
        ->and((float) $stored['total_ht'])->toBe(2400.0);
});

it('links the payment mode and, where the projects module runs, the project', function () {
    $mode = $this->raw->list('setup/dictionary/payment_types', ['limit' => 1, 'active' => 1])[0] ?? null;

    try {
        $project = $this->raw->list('projects', ['limit' => 1, 'properties' => 'id'])[0] ?? null;
    } catch (DolibarrApiException) {
        $project = null;
        fwrite(STDERR, "Live suite: no project available on {$this->status['dolibarr_version']}, project link not exercised\n");
    }

    expect($mode)->not->toBeNull('No payment mode on this instance.');

    $stored = ($this->create)(array_filter([
        'date' => app(DolibarrDates::class)->today()->format('Y-m-d'),
        'payment_mode_id' => (int) $mode['id'],
        'project_id' => $project === null ? null : (int) $project['id'],
    ]));

    expect($stored['mode_reglement_id'])->toBe((string) $mode['id'])
        ->and($stored['fk_project'])->toBe($project === null ? null : (string) $project['id']);
});

it('reports a third party or a project that does not exist, creating nothing', function (array $arguments) {
    $before = $this->raw->list('proposals', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id']);

    $this->callTool(CreateProposal::class, ['socid' => $this->seedCustomer(), 'date' => '2026-03-15', ...$arguments])
        ->assertHasErrors(['Dolibarr refused the request']);

    expect($this->raw->list('proposals', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id']))->toBe($before);
})->with([
    'third party' => [['socid' => 999999999]],
    'project' => [['project_id' => 999999999]],
]);

it('lets a restricted user create a proposal for their own third party only', function () {
    $foreign = $this->seedCustomer();
    $socids = $this->actAsRestrictedUser();
    $before = $this->raw->list('proposals', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id']);

    $this->callTool(CreateProposal::class, ['socid' => $foreign, 'date' => '2026-03-15'])
        ->assertHasErrors([version_compare($this->status['dolibarr_version'], '23.0.3', '<') ? "Third party {$foreign} does not exist or is not visible to you." : 'Dolibarr refused the request (HTTP 404)']);

    expect($this->raw->list('proposals', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id']))->toBe($before);

    $stored = ($this->create)(['socid' => $socids[0], 'date' => '2026-03-15']);

    expect($stored['socid'])->toBe((string) $socids[0]);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(CreateProposal::class, [...['socid' => 1, 'date' => '2026-03-15'], ...$arguments], $message);
})->with([
    'no customer' => [['socid' => null], 'socid'],
    'customer as a name' => [['socid' => 'Acme'], 'socid'],
    'customer_id instead of socid' => [['customer_id' => 1], 'Unknown argument(s): customer_id.'],
    'no date' => [['date' => null], 'date'],
    'date and time' => [['date' => '2026-03-15T10:00:00'], 'date'],
    'timestamp' => [['date' => 1773493200], 'date'],
    'impossible date' => [['date' => '2026-13-01'], 'date'],
    'payment mode 0' => [['payment_mode_id' => 0], 'payment mode id'],
    'empty note' => [['note_public' => ''], 'note public'],
    'free line without description' => [['lines' => [['qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_type' => 1]]], 'lines.0: A free line needs a description'],
    'free line without type' => [['lines' => [['desc' => 'x', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0]]], 'lines.0: A free line needs its type'],
    'product line with a type' => [['lines' => [['qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_id' => 1, 'product_type' => 0]]], 'lines.0: product_type is taken from the product'],
    'line without price' => [['lines' => [['desc' => 'x', 'qty' => 1, 'tva_tx' => 0]]], 'subprice'],
    'line with a total' => [['lines' => [['desc' => 'x', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'total_ht' => 10]]], 'lines.0'],
    'line with a rank' => [['lines' => [['desc' => 'x', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'rang' => 1]]], 'lines.0'],
    'negative discount' => [['lines' => [['desc' => 'x', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'remise_percent' => -5]]], 'remise_percent'],
    'product as a reference' => [['lines' => [['desc' => 'x', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_id' => 'SR26030130']]], 'product_id'],
    'lines as text' => [['lines' => 'one line'], 'lines'],
    'Python argument' => [['payment_mode' => 2], 'Unknown argument(s): payment_mode.'],
]);
