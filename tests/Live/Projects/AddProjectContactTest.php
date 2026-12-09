<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\McpContext;
use App\Mcp\Tools\Projects\AddProjectContact;
use Illuminate\Support\Str;
use Tests\Live\Projects\DeletesLiveProjects;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveProjects::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    if (! McpContext::current()->identity->hasRight('projet.creer')) {
        $this->markTestSkipped('The projects module is disabled on this instance.');
    }

    if (! McpContext::current()->version->atLeast('23')) {
        $this->markTestSkipped('The project contacts endpoints appear in Dolibarr 23.');
    }

    $this->userId = McpContext::current()->identity->id;
    $this->projectId = (int) $this->raw->post('projects', ['ref' => 'auto', 'title' => 'MCP live test projects ' . Str::random(8)]);
});

afterEach(function () {
    if (isset($this->projectId)) {
        $this->deleteLiveProject($this->projectId);
    }
});

it('assigns a user in every project role and returns the contacts', function (string $role) {
    $result = $this->callTool(AddProjectContact::class, ['project_id' => $this->projectId, 'contact_id' => $this->userId, 'type_contact' => $role, 'source' => 'internal'])
        ->assertOk()
        ->json();

    expect($result['count'])->toBe(1)
        ->and($result['items'][0])->toMatchArray(['id' => (string) $this->userId, 'source' => 'internal', 'code' => $role])
        ->and($result['items'][0])->not->toHaveKeys(['login', 'address', 'photo']);
})->with(['PROJECTLEADER', 'PROJECTCONTRIBUTOR']);

it('assigns a third-party contact', function () {
    $contact = $this->raw->list('contacts', ['limit' => 1, 'properties' => 'id']);

    if ($contact === []) {
        $this->markTestSkipped('No third-party contact on this instance.');
    }

    $result = $this->callTool(AddProjectContact::class, ['project_id' => $this->projectId, 'contact_id' => (int) $contact[0]['id'], 'type_contact' => 'PROJECTLEADER', 'source' => 'external'])
        ->assertOk()
        ->json();

    expect($result['items'][0])->toMatchArray(['id' => (string) $contact[0]['id'], 'source' => 'external', 'code' => 'PROJECTLEADER']);
});

it('refuses a role already held, after reading the contacts and without assigning', function () {
    $arguments = ['project_id' => $this->projectId, 'contact_id' => $this->userId, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal'];
    $this->callTool(AddProjectContact::class, $arguments)->assertOk();

    $this->callTool(AddProjectContact::class, $arguments)
        ->assertHasErrors(["The internal contact {$this->userId} already has the role PROJECTLEADER on project {$this->projectId}."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'GET']);
});

it('refuses a role the dictionary does not give, listing the accepted ones, without assigning', function (string $role) {
    $this->callTool(AddProjectContact::class, ['project_id' => $this->projectId, 'contact_id' => $this->userId, 'type_contact' => $role, 'source' => 'internal'])
        ->assertHasErrors(["Unknown role {$role} for an internal contact of a project. Accepted: "]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET'])
        ->and($this->raw->get("projects/{$this->projectId}/contacts"))->toBe([]);
})->with(['NOSUCHCODE', 'TASKEXECUTIVE', 'BILLING', 'projectleader']);

it('assigns nothing for a user that does not exist', function () {
    // 23 stores the link, which the tool removes; 24 refuses it itself.
    $this->callTool(AddProjectContact::class, ['project_id' => $this->projectId, 'contact_id' => 99999999, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal'])
        ->assertHasErrors([McpContext::current()->version->atLeast('24') ? 'Dolibarr refused the request (HTTP 500)' : 'There is no user 99999999: nothing was assigned']);

    expect($this->raw->get("projects/{$this->projectId}/contacts"))->toBe([]);
});

it('reports a project Dolibarr does not have', function () {
    $this->callTool(AddProjectContact::class, ['project_id' => 99999999, 'contact_id' => $this->userId, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid payloads before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(AddProjectContact::class, [
        'project_id' => $this->projectId, 'contact_id' => $this->userId, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal', ...$arguments,
    ], $message);
})->with([
    'unknown source' => [['source' => 'user'], 'The source argument must be one of: internal, external.'],
    'numeric role id' => [['type_contact' => 160], 'type contact'],
    'role with a quote' => [['type_contact' => "PROJECTLEADER'"], 'type contact'],
    'role with a slash' => [['type_contact' => 'PROJECT/LEADER'], 'type contact'],
    'contact 0' => [['contact_id' => 0], 'contact id'],
    'contact login' => [['contact_id' => 'admin'], 'contact id'],
    'task list' => [['affect_to_tasks' => []], 'Unknown argument(s): affect_to_tasks.'],
]);
