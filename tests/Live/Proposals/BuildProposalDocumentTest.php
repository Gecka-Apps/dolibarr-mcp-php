<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Proposals\BuildProposalDocument;
use App\Support\Settings;
use Tests\Live\Proposals\SeedsProposals;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsProposals::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

afterEach(function () {
    $this->deleteSeeds();
});

it('builds the PDF of a proposal and describes it without its content', function (string $status) {
    $id = $this->seedProposal($status);
    $ref = $this->raw->get("proposals/{$id}")['ref'];
    app(Settings::class)->set(Settings::DOLIBARR_URL, env('DOLIBARR_LIVE_URL'));

    $response = $this->callTool(BuildProposalDocument::class, ['proposal_id' => $id])->assertOk();
    $result = $response->json();

    expect($result)->toMatchArray(['proposal_id' => $id, 'ref' => $ref, 'filename' => "{$ref}.pdf", 'content_type' => 'application/pdf'])
        ->and($result['size'])->toBeInt()->toBeGreaterThan(1000)
        ->and($result)->not->toHaveKey('content')
        ->and(strlen(json_encode($result)))->toBeLessThan(1000)
        ->and($this->raw->get("proposals/{$id}")['last_main_doc'])->toEndWith("{$ref}/{$ref}.pdf");

    if (preg_match('#/api(/index\.php)?/?$#', (string) env('DOLIBARR_LIVE_URL')) === 1) {
        expect($result['url'])->toContain('/document.php?modulepart=propal&file=' . rawurlencode("{$ref}/{$ref}.pdf"));
    }
})->with(['draft', 'validated', 'signed']);

it('builds with the model and the language given', function () {
    $id = $this->seedProposal('validated');

    $result = $this->callTool(BuildProposalDocument::class, ['proposal_id' => $id, 'template' => 'cyan', 'langcode' => 'en_US'])->assertOk()->json();

    expect($result)->toMatchArray(['template' => 'cyan', 'langcode' => 'en_US']);
});

it('reports a model that does not exist', function () {
    $id = $this->seedProposal('validated');

    $this->callTool(BuildProposalDocument::class, ['proposal_id' => $id, 'template' => 'nosuchmodel'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 500)']);
});

it('builds nothing for a restricted user on the proposal of a third party they cannot see', function () {
    $socids = $this->actAsRestrictedUser();
    $foreign = $this->seedProposal('validated');
    $mine = $this->seedProposal('validated', null, $socids[0]);

    $this->callTool(BuildProposalDocument::class, ['proposal_id' => $foreign])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 403)']);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(["proposals/{$foreign}"])
        ->and($this->raw->get("proposals/{$foreign}")['last_main_doc'])->toBeEmpty();

    $this->callTool(BuildProposalDocument::class, ['proposal_id' => $mine])->assertOk();
});

it('reports a proposal that does not exist, building nothing', function () {
    $this->callTool(BuildProposalDocument::class, ['proposal_id' => 999999999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['proposals/999999999']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(BuildProposalDocument::class, ['proposal_id' => 1, ...$arguments], $message);
})->with([
    'no identifier' => [['proposal_id' => null], 'proposal id'],
    'ODT model path' => [['template' => 'generic_proposal_odt:/tmp/x.odt'], 'template'],
    'path traversal' => [['template' => '../../azur'], 'template'],
    'empty model' => [['template' => ''], 'template'],
    'language code alone' => [['langcode' => 'fr'], 'langcode'],
    'language with a dash' => [['langcode' => 'fr-FR'], 'langcode'],
    'module part' => [['modulepart' => 'facture'], 'Unknown argument(s): modulepart.'],
    'file name' => [['original_file' => 'a/b.pdf'], 'Unknown argument(s): original_file.'],
]);
