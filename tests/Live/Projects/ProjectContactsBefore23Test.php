<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Projects\GetProjectContacts;
use Illuminate\Support\Str;
use Tests\Live\Projects\DeletesLiveProjects;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveProjects::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    if (McpContext::current()->version->atLeast('23')) {
        $this->markTestSkipped('The instance runs Dolibarr 23 or newer.');
    }

    if (! McpContext::current()->identity->hasRight('projet.lire')) {
        $this->markTestSkipped('The projects module is disabled on this instance.');
    }
});

// Before 23 the project contacts endpoints do not exist: the three tools
// are not offered, and Dolibarr has no route for them.
it('offers no project contact tool, the endpoints being absent', function () {
    $names = DolibarrServer::tools()->names();

    foreach (['get_project_contacts', 'add_project_contact', 'remove_project_contact'] as $tool) {
        expect($names)->not->toContain($tool);
    }

    $this->callTool(GetProjectContacts::class, ['project_id' => 1])->assertNotRegistered();

    $id = (int) $this->raw->post('projects', ['ref' => 'auto', 'title' => 'MCP live test projects ' . Str::random(6)]);

    try {
        expect(fn() => $this->raw->get("projects/{$id}/contacts"))->toThrow(DolibarrApiException::class);
    } finally {
        $this->deleteLiveProject($id);
    }
});
