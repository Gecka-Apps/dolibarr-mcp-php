<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Projects\DeleteProject;
use Tests\Feature\Mcp\Support\InteractsWithMcp;
use Tests\Feature\Mcp\Tools\Orders\DeletingDolibarrClient;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->dolibarr = new DeletingDolibarrClient();
    $this->actAsMcpUser($this->mcpUser(['can_delete' => true]), ['projet.supprimer', 'societe.client.voir']);
    $this->dolibarr->respond('GET', 'projects/6', $this->dolibarrFixture('project/detail'))
        ->respond('DELETE', 'projects/6', ['success' => ['code' => 200, 'message' => 'Project deleted']]);
});

it('deletes the project, checks it is gone and tells which one it was', function () {
    DolibarrServer::tool(DeleteProject::class, ['project_id' => 6])
        ->assertOk()
        ->assertSee('{"deleted":{"id":"685","ref":"REF-0001","title":"Title 1"}}');

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'DELETE', 'GET']);
});

it('reports a deletion Dolibarr claims but did not do', function () {
    $this->dolibarr->loseDeletions = true;

    DolibarrServer::tool(DeleteProject::class, ['project_id' => 6])
        ->assertHasErrors(['Dolibarr answered that project 6 was deleted, but it still exists: nothing was deleted.']);
});

it('reports a project Dolibarr refuses to delete', function () {
    $this->dolibarr->respond('DELETE', 'projects/6', new DolibarrApiException('Forbidden', 403));

    DolibarrServer::tool(DeleteProject::class, ['project_id' => 6])->assertHasErrors(['Dolibarr refused the request (HTTP 403): Forbidden']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'DELETE']);
});

it('deletes nothing when the project cannot be read', function () {
    $this->dolibarr->respond('GET', 'projects/6', new DolibarrApiException('Not Found: Project with supplied id not found', 404));

    DolibarrServer::tool(DeleteProject::class, ['project_id' => 6])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Project with supplied id not found']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an id that cannot exist', function (mixed $id) {
    DolibarrServer::tool(DeleteProject::class, ['project_id' => $id])->assertHasErrors(['project id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([0, -1, 'PJ2607-0001']);
