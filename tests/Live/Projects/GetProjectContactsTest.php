<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\McpContext;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Projects\GetProjectContacts;
use Illuminate\Support\Str;
use Tests\Live\Projects\DeletesLiveProjects;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveProjects::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    if (! McpContext::current()->identity->hasRight('projet.lire')) {
        $this->markTestSkipped('The projects module is disabled on this instance.');
    }

    if (! McpContext::current()->version->atLeast('23')) {
        $this->markTestSkipped('The project contacts endpoints appear in Dolibarr 23.');
    }
});

afterEach(function () {
    if (isset($this->projectId)) {
        $this->deleteLiveProject($this->projectId);
    }
});

it('lists a user and a third-party contact reduced to identity and role', function () {
    $userId = McpContext::current()->identity->id;
    $contact = $this->raw->list('contacts', ['limit' => 1, 'properties' => 'id,socid']);
    $this->projectId = (int) $this->raw->post('projects', ['ref' => 'auto', 'title' => 'MCP live test projects ' . Str::random(8)]);
    $this->raw->post("projects/{$this->projectId}/contacts", ['fk_socpeople' => $userId, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal']);

    if ($contact !== []) {
        $this->raw->post("projects/{$this->projectId}/contacts", ['fk_socpeople' => (int) $contact[0]['id'], 'type_contact' => 'PROJECTCONTRIBUTOR', 'source' => 'external']);
    }

    $result = $this->callTool(GetProjectContacts::class, ['project_id' => $this->projectId])->assertOk()->json();

    expect($result['count'])->toBe($contact === [] ? 1 : 2);

    foreach ($result['items'] as $item) {
        expect(array_keys($item))->toEqualCanonicalizing(['id', 'source', 'socid', 'firstname', 'lastname', 'email', 'code', 'libelle', 'status', 'statuscontact']);
    }

    $byKey = collect($result['items'])->keyBy(fn(array $item): string => "{$item['source']}:{$item['id']}:{$item['code']}");

    expect($byKey)->toHaveKey("internal:{$userId}:PROJECTLEADER");

    if ($contact !== []) {
        expect($byKey["external:{$contact[0]['id']}:PROJECTCONTRIBUTOR"]['socid'])->toBe((string) $contact[0]['socid']);
    }
});

it('returns an empty list for a project without contacts', function () {
    $this->projectId = (int) $this->raw->post('projects', ['ref' => 'auto', 'title' => 'MCP live test projects ' . Str::random(8)]);

    $this->callTool(GetProjectContacts::class, ['project_id' => $this->projectId])->assertOk()->assertSee('{"count":0,"items":[]}');
});

it('reports a project Dolibarr does not have', function () {
    $this->callTool(GetProjectContacts::class, ['project_id' => 99999999])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid ids before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetProjectContacts::class, $arguments, $message);
})->with([
    'missing' => [[], 'project id'],
    'zero' => [['project_id' => 0], 'project id'],
    'reference' => [['project_id' => 'PJ-1'], 'project id'],
    'role filter' => [['project_id' => 1, 'type' => 'PROJECTLEADER'], 'Unknown argument(s): type.'],
]);

it('is offered from Dolibarr 23 only', function () {
    expect(in_array('get_project_contacts', DolibarrServer::tools()->names(), true))->toBe(McpContext::current()->version->atLeast('23'));
});
