<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Projects\AddProjectContact;
use App\Mcp\Tools\Projects\DeleteProject;
use App\Mcp\Tools\Projects\GetProjectById;
use App\Mcp\Tools\Projects\GetProjectContacts;
use App\Mcp\Tools\Projects\RemoveProjectContact;
use App\Mcp\Tools\Projects\UpdateProject;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

// The endpoints of one project serve any project to a caller restricted to
// their own third parties, so each tool reads the third party first.

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser(
        $this->mcpUser(['can_write' => true, 'can_delete' => true]),
        ['projet.lire', 'projet.creer', 'projet.supprimer'],
    );
    $this->dolibarr->respond('GET', 'projects/6', ['id' => '6', 'socid' => '7', 'title' => 'Other'])
        ->respond('GET', 'thirdparties/7', new DolibarrApiException('Access not allowed for login jdoe', 403))
        ->respond('GET', 'setup/dictionary/contact_types', [['code' => 'PROJECTLEADER', 'type' => 'project', 'source' => 'internal']]);
});

it('refuses the project of a third party the restricted caller may not see, before acting', function (string $tool, array $arguments) {
    DolibarrServer::tool($tool, ['project_id' => 6, ...$arguments])
        ->assertHasErrors(['Project 6 belongs to a third party you may not see.']);

    expect(array_column($this->dolibarr->calls, 'method'))->each->toBe('GET')
        ->and(array_column($this->dolibarr->calls, 'path'))->toContain('thirdparties/7');
})->with([
    'detail' => [GetProjectById::class, []],
    'update' => [UpdateProject::class, ['title' => 'Mine']],
    'deletion' => [DeleteProject::class, []],
    'contacts' => [GetProjectContacts::class, []],
    'assignment' => [AddProjectContact::class, ['contact_id' => 2, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal']],
    'removal' => [RemoveProjectContact::class, ['contact_id' => 2, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal']],
]);

it('serves the project of a third party the restricted caller sees', function () {
    $this->dolibarr->respond('GET', 'thirdparties/7', ['id' => '7']);

    DolibarrServer::tool(GetProjectById::class, ['project_id' => 6, 'fields' => 'id,title'])->assertOk()->assertSee('{"id":"6","title":"Other"}');

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['projects/6', 'thirdparties/7']);
});

it('serves a project without third party without reading one', function () {
    $this->dolibarr->respond('GET', 'projects/6', ['id' => '6', 'socid' => null, 'title' => 'Internal']);

    DolibarrServer::tool(GetProjectById::class, ['project_id' => 6, 'fields' => 'id'])->assertOk();

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['projects/6']);
});

it('reads no third party for a caller who sees every third party', function () {
    $this->actAsMcpUser($this->mcpUser(), ['projet.lire', 'societe.client.voir']);

    DolibarrServer::tool(GetProjectById::class, ['project_id' => 6, 'fields' => 'id'])->assertOk();

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['projects/6']);
});
