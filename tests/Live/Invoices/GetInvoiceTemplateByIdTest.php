<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Invoices\GetInvoiceTemplateById;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    // The template list exists from Dolibarr 23 only: the latest invoice
    // generated from a template names one on every version.
    $generated = $this->raw->list('invoices', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'fk_fac_rec_source', 'sqlfilters' => '(t.fk_fac_rec_source:>:0)']);
    $this->templateId = (int) ($generated[0]['fk_fac_rec_source'] ?? 0);

    if ($this->templateId === 0) {
        $this->markTestSkipped('No invoice of the instance comes from a template.');
    }
});

it('returns the template with its recurrence, lines reduced and dates formatted', function () {
    $template = $this->callTool(GetInvoiceTemplateById::class, ['template_id' => $this->templateId])->assertOk()->json();

    expect($template['id'])->toBe((string) $this->templateId)
        ->and($template)->toHaveKeys(['title', 'socid', 'frequency', 'unit_frequency', 'date_when', 'nb_gen_done', 'note_private', 'lines']);

    foreach ($template['lines'] as $line) {
        expect(array_diff(array_keys($line), EntityDefinition::of('invoice_template')->lineFields()))->toBe([])
            ->and($line['date_start_fill'] ?? '0')->toBeIn(['0', '1', 0, 1]);
    }

    $this->assertNoRawTimestamps($template, 'template');
    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('returns the requested fields and refuses unknown ones', function () {
    $template = $this->callTool(GetInvoiceTemplateById::class, ['template_id' => $this->templateId, 'fields' => 'id,title,date_when'])->assertOk()->json();

    expect(array_keys($template))->toBe(['id', 'title', 'date_when']);

    $this->callTool(GetInvoiceTemplateById::class, ['template_id' => $this->templateId, 'fields' => 'id,titre_bis'])->assertHasErrors(['Unknown field(s): titre_bis.']);
});

it('reports a template that does not exist, which Dolibarr answers with empty fields', function (int $id) {
    $this->callTool(GetInvoiceTemplateById::class, ['template_id' => $id])->assertHasErrors(["No invoice template has the id {$id}."]);
})->with([999999999]);

it('refuses an invalid id before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetInvoiceTemplateById::class, $arguments, $message);
})->with([
    'missing' => [[], 'template id'],
    'zero' => [['template_id' => 0], 'template id'],
    'title' => [['template_id' => 'Hosting'], 'template id'],
    'invoice id name' => [['invoice_id' => 1], 'Unknown argument(s): invoice_id.'],
]);
