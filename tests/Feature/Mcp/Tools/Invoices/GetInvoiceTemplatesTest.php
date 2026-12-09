<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\GetInvoiceTemplates;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->user = $this->mcpUser();
    $this->actAsMcpUser($this->user, ['facture.lire', 'societe.client.voir']);
    $this->dolibarr->respond('GET', 'invoices/templates', $this->dolibarrFixture('invoice_template/list'));
});

it('lists templates with the summary properties and dated recurrences', function () {
    $page = DolibarrServer::tool(GetInvoiceTemplates::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'invoices/templates',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => implode(',', EntityDefinition::of('invoice_template')->summary()),
        ],
    ]])
        ->and($page['count'])->toBe(3)
        ->and($page['items'][0])->toMatchArray([
            'id' => '90',
            'title' => 'Title 1',
            'date_when' => '2027-04-27T00:00:00+11:00',
            'date_last_gen' => null,
        ]);
});

it('is offered from Dolibarr 23 only', function (string $version, bool $listed) {
    $this->actAsMcpUser($this->user, ['facture.lire'], new DolibarrVersion($version));

    expect(in_array('get_invoice_templates', DolibarrServer::tools()->names(), true))->toBe($listed);
})->with([['22.0.5', false], ['23.0.0', true], ['24.0.4', true]]);

it('filters on a customer through the third party column, never thirdparty_ids', function (array $rights, array $expected, ?string $absent) {
    $this->actAsMcpUser($this->user, $rights);

    DolibarrServer::tool(GetInvoiceTemplates::class, ['socid' => 62])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray($expected);

    if ($absent !== null) {
        expect($this->dolibarr->calls[0]['data'])->not->toHaveKey($absent);
    }
})->with([
    'sees every third party' => [['facture.lire', 'societe.client.voir'], ['sqlfilters' => '(t.fk_soc:=:62)'], 'thirdparty_ids'],
    'restricted' => [['facture.lire'], ['sqlfilters' => '(t.fk_soc:=:62)'], 'thirdparty_ids'],
]);

it('filters on a template status', function (string $status) {
    DolibarrServer::tool(GetInvoiceTemplates::class, ['status' => $status])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['status' => $status]);
})->with(['draft', 'active', 'suspended']);

it('sorts by an output field through its column', function (string $field, string $column) {
    DolibarrServer::tool(GetInvoiceTemplates::class, ['sortfield' => $field, 'sortorder' => 'DESC'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['sortfield' => $column, 'sortorder' => 'DESC']);
})->with([['title', 't.titre'], ['date_when', 't.date_when'], ['fk_project', 't.fk_projet']]);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(GetInvoiceTemplates::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'invoice status' => [['status' => 'paid'], 'The status argument must be one of: draft, active, suspended.'],
    'numeric status' => [['status' => 1], 'The status argument must be one of: draft, active, suspended.'],
    'customer zero' => [['socid' => 0], 'socid'],
    'SQL column' => [['sortfield' => 't.titre'], 'The sortfield argument must be one of: id, title,'],
    'limit too high' => [['limit' => 101], 'limit'],
]);

it('returns an empty page when nothing matches', function () {
    $this->dolibarr->respond('GET', 'invoices/templates', []);

    DolibarrServer::tool(GetInvoiceTemplates::class, ['status' => 'suspended'])->assertSee('{"count":0,"page":1,"items":[]}');
});
