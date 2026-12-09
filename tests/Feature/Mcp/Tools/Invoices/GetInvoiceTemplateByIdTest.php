<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\GetInvoiceTemplateById;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['facture.lire']);
    $this->template = $this->dolibarrFixture('invoice_template/detail');
    $this->dolibarr->respond('GET', 'invoices/templates/90', $this->template);
});

it('returns the template with its recurrence, dated, and its lines reduced', function () {
    $template = DolibarrServer::tool(GetInvoiceTemplateById::class, ['template_id' => 90])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => 'invoices/templates/90', 'data' => []]])
        ->and($template)->toMatchArray([
            'id' => '90',
            'title' => 'Title 1',
            'frequency' => '2',
            'date_when' => '2027-04-27T00:00:00+11:00',
            'date_last_gen' => null,
            'note_private' => 'Note private 1',
        ])
        ->and($template['lines'])->toHaveCount(2);

    foreach ($template['lines'] as $line) {
        expect(array_diff(array_keys($line), EntityDefinition::of('invoice_template')->lineFields()))->toBe([])
            ->and($line)->toHaveKeys(['id', 'qty', 'subprice', 'date_start_fill', 'date_end_fill']);
    }
});

it('returns the requested fields and refuses unknown ones', function () {
    DolibarrServer::tool(GetInvoiceTemplateById::class, ['template_id' => 90, 'fields' => 'id,title,nb_gen_done'])
        ->assertSee('{"id":"90","title":"Title 1","nb_gen_done":"0"}');

    DolibarrServer::tool(GetInvoiceTemplateById::class, ['template_id' => 90, 'fields' => 'id,titel'])
        ->assertHasErrors(['Unknown field(s): titel.']);
});

it('reports an unknown template, which Dolibarr answers with empty fields', function () {
    $this->dolibarr->respond('GET', 'invoices/templates/999', array_map(fn(): mixed => null, $this->template));

    DolibarrServer::tool(GetInvoiceTemplateById::class, ['template_id' => 999])->assertHasErrors(['No invoice template has the id 999.']);
});

it('refuses an invalid id before calling Dolibarr', function (array $arguments) {
    DolibarrServer::tool(GetInvoiceTemplateById::class, $arguments)->assertHasErrors(['template id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing' => [[]],
    'zero' => [['template_id' => 0]],
    'title' => [['template_id' => 'Hosting']],
]);
