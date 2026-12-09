<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use App\Mcp\Tools\Projects\RemoveProjectContact;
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

    // Assign through the raw API.
    $this->assign = fn(int $id, string $role, string $source) => $this->raw->post("projects/{$this->projectId}/contacts", ['fk_socpeople' => $id, 'type_contact' => $role, 'source' => $source]);

    // Assignments of the project as source:id:role.
    $this->assigned = fn(): array => array_map(
        fn(array $contact): string => "{$contact['source']}:{$contact['id']}:{$contact['code']}",
        $this->raw->get("projects/{$this->projectId}/contacts"),
    );
});

afterEach(function () {
    if (isset($this->projectId)) {
        $this->deleteLiveProject($this->projectId);
    }
});

it('removes one role and keeps the others', function () {
    ($this->assign)($this->userId, 'PROJECTLEADER', 'internal');
    ($this->assign)($this->userId, 'PROJECTCONTRIBUTOR', 'internal');

    $result = $this->callTool(RemoveProjectContact::class, ['project_id' => $this->projectId, 'contact_id' => $this->userId, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal'])
        ->assertOk()
        ->json();

    expect($result['count'])->toBe(1)
        ->and(($this->assigned)())->toBe(["internal:{$this->userId}:PROJECTCONTRIBUTOR"]);
});

it('removes a third-party contact', function () {
    $contact = $this->raw->list('contacts', ['limit' => 1, 'properties' => 'id']);

    if ($contact === []) {
        $this->markTestSkipped('No third-party contact on this instance.');
    }

    ($this->assign)((int) $contact[0]['id'], 'PROJECTLEADER', 'external');

    $this->callTool(RemoveProjectContact::class, ['project_id' => $this->projectId, 'contact_id' => (int) $contact[0]['id'], 'type_contact' => 'PROJECTLEADER', 'source' => 'external'])
        ->assertOk()
        ->assertSee('{"count":0,"items":[]}');
});

it('refuses a role the contact does not hold, without removing anything', function (string $role, string $source, int $offset) {
    ($this->assign)($this->userId, 'PROJECTLEADER', 'internal');

    $this->callTool(RemoveProjectContact::class, ['project_id' => $this->projectId, 'contact_id' => $this->userId + $offset, 'type_contact' => $role, 'source' => $source])
        ->assertHasErrors(['does not have the role']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET'])
        ->and(($this->assigned)())->toBe(["internal:{$this->userId}:PROJECTLEADER"]);
})->with([
    'other role' => ['PROJECTCONTRIBUTOR', 'internal', 0],
    'other source' => ['PROJECTLEADER', 'external', 0],
    'unknown role' => ['NOSUCHCODE', 'internal', 0],
    'other user' => ['PROJECTLEADER', 'internal', 1000000],
]);

it('refuses to remove a third-party contact that shares its ID and role with an assigned user, which Dolibarr would remove instead', function () {
    try {
        $this->raw->get("contacts/{$this->userId}");
    } catch (DolibarrApiException) {
        $this->markTestSkipped("No third-party contact has the ID {$this->userId} of the live user.");
    }

    ($this->assign)($this->userId, 'PROJECTLEADER', 'internal');
    ($this->assign)($this->userId, 'PROJECTLEADER', 'external');

    $this->callTool(RemoveProjectContact::class, ['project_id' => $this->projectId, 'contact_id' => $this->userId, 'type_contact' => 'PROJECTLEADER', 'source' => 'external'])
        ->assertHasErrors(['and Dolibarr would remove that user instead of the third-party contact']);

    // The Dolibarr behaviour the refusal avoids: the raw call removes the user.
    $this->raw->delete("projects/{$this->projectId}/contact/{$this->userId}/PROJECTLEADER");

    expect(($this->assigned)())->toBe(["external:{$this->userId}:PROJECTLEADER"]);
});

it('reports a project Dolibarr does not have', function () {
    $this->callTool(RemoveProjectContact::class, ['project_id' => 99999999, 'contact_id' => $this->userId, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid payloads before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(RemoveProjectContact::class, [
        'project_id' => $this->projectId, 'contact_id' => $this->userId, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal', ...$arguments,
    ], $message);
})->with([
    'no source' => [['source' => null], 'source'],
    'unknown source' => [['source' => 'both'], 'The source argument must be one of: internal, external.'],
    'role with a path' => [['type_contact' => '../../users'], 'type contact'],
    'negative contact' => [['contact_id' => -1], 'contact id'],
    'link row id' => [['rowid' => 12], 'Unknown argument(s): rowid.'],
]);
