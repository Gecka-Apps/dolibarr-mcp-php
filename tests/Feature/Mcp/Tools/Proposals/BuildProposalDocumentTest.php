<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Proposals\BuildProposalDocument;
use App\Support\Settings;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['propal.creer']);
    $this->dolibarr->respond('GET', 'proposals/500', $this->dolibarrFixture('proposal/signed'));
    $this->dolibarr->respond('PUT', 'documents/builddoc', $this->dolibarrFixture('proposal/document'));
});

it('builds the document named after the proposal and describes the file without its content', function () {
    $result = DolibarrServer::tool(BuildProposalDocument::class, ['proposal_id' => 500])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'proposals/500', 'data' => []],
        ['method' => 'PUT', 'path' => 'documents/builddoc', 'data' => ['modulepart' => 'propal', 'original_file' => 'REF-0008/REF-0008.pdf']],
    ])
        ->and($result)->toBe([
            'proposal_id' => 500,
            'ref' => 'REF-0008',
            'filename' => 'Filename 1',
            'content_type' => 'Content-type 1',
            'size' => 92075,
            'template' => 'Template 1',
            'langcode' => 'Langcode 1',
        ]);
});

it('passes the model and the language given', function () {
    DolibarrServer::tool(BuildProposalDocument::class, ['proposal_id' => 500, 'template' => 'cyan', 'langcode' => 'en_US'])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toBe(['modulepart' => 'propal', 'original_file' => 'REF-0008/REF-0008.pdf', 'doctemplate' => 'cyan', 'langcode' => 'en_US']);
});

it('links to the document page of Dolibarr when its API URL is the usual one', function (string $api, ?string $url) {
    app(Settings::class)->set(Settings::DOLIBARR_URL, $api);

    $result = DolibarrServer::tool(BuildProposalDocument::class, ['proposal_id' => 500])->assertOk()->json();

    expect($result['url'] ?? null)->toBe($url);
})->with([
    'index.php' => ['https://erp.example.test/dolibarr/api/index.php', 'https://erp.example.test/dolibarr/document.php?modulepart=propal&file=REF-0008%2FREF-0008.pdf'],
    'rewritten' => ['https://erp.example.test/api', 'https://erp.example.test/document.php?modulepart=propal&file=REF-0008%2FREF-0008.pdf'],
    'unusual' => ['https://erp.example.test/rest', null],
]);

it('explains a model that writes no PDF', function () {
    $this->dolibarr->respond('PUT', 'documents/builddoc', new DolibarrApiException('Not Found: File not found', 404));

    DolibarrServer::tool(BuildProposalDocument::class, ['proposal_id' => 500])
        ->assertHasErrors(['Dolibarr ran the document model but wrote no file REF-0008.pdf: the model produces another format than PDF.']);
});

it('builds nothing when the proposal cannot be read', function () {
    $this->dolibarr->respond('GET', 'proposals/500', new DolibarrApiException('Forbidden: Access not allowed for login test', 403));

    DolibarrServer::tool(BuildProposalDocument::class, ['proposal_id' => 500])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 403): Forbidden: Access not allowed for login test']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses a model or a language that is not a plain name before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(BuildProposalDocument::class, ['proposal_id' => 500, ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'ODT path' => [['template' => 'generic_proposal_odt:/var/lib/doc.odt'], 'template'],
    'traversal' => [['template' => '../azur'], 'template'],
    'language without country' => [['langcode' => 'fr'], 'langcode'],
    'language in lower case' => [['langcode' => 'fr_fr'], 'langcode'],
    'file name' => [['original_file' => 'x.pdf'], 'Unknown argument(s): original_file.'],
]);
