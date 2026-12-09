<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Projects\AddProjectContact;
use Tests\Feature\Mcp\Support\FakeDolibarrClient;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

/**
 * Project and task contact types, as GET setup/dictionary/contact_types
 * answers with type=project on a Dolibarr with the default dictionary.
 */
const ADD_PROJECT_CONTACT_TYPES = [
    ['rowid' => '161', 'code' => 'PROJECTCONTRIBUTOR', 'type' => 'project', 'label' => 'Intervenant', 'source' => 'internal', 'module' => null, 'position' => '0'],
    ['rowid' => '171', 'code' => 'PROJECTCONTRIBUTOR', 'type' => 'project', 'label' => 'Intervenant', 'source' => 'external', 'module' => null, 'position' => '0'],
    ['rowid' => '160', 'code' => 'PROJECTLEADER', 'type' => 'project', 'label' => 'Chef de Projet', 'source' => 'internal', 'module' => null, 'position' => '0'],
    ['rowid' => '170', 'code' => 'PROJECTLEADER', 'type' => 'project', 'label' => 'Chef de Projet', 'source' => 'external', 'module' => null, 'position' => '0'],
    ['rowid' => '181', 'code' => 'TASKCONTRIBUTOR', 'type' => 'project_task', 'label' => 'Intervenant', 'source' => 'internal', 'module' => null, 'position' => '0'],
    ['rowid' => '180', 'code' => 'TASKEXECUTIVE', 'type' => 'project_task', 'label' => 'Responsable', 'source' => 'internal', 'module' => null, 'position' => '0'],
];

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['projet.creer', 'societe.client.voir']);
    $this->dolibarr->respond('GET', 'setup/dictionary/contact_types', ADD_PROJECT_CONTACT_TYPES);
    $this->contacts = array_replace($this->dolibarrFixture('project/contacts')[0], ['source' => 'internal', 'id' => '2', 'code' => 'PROJECTLEADER', 'socid' => '-1']);
});

it('checks the role and the existing contacts, assigns, and returns the contacts', function () {
    $this->dolibarr->respond('GET', 'projects/6/contacts', [$this->contacts]);

    DolibarrServer::tool(AddProjectContact::class, ['project_id' => 6, 'contact_id' => 12, 'type_contact' => 'PROJECTCONTRIBUTOR', 'source' => 'external'])
        ->assertOk()
        ->assertSee('"count":1');

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'setup/dictionary/contact_types', 'data' => ['type' => 'project', 'active' => 1, 'limit' => 100]],
        ['method' => 'GET', 'path' => 'projects/6/contacts', 'data' => []],
        ['method' => 'POST', 'path' => 'projects/6/contacts', 'data' => ['fk_socpeople' => 12, 'type_contact' => 'PROJECTCONTRIBUTOR', 'source' => 'external']],
        ['method' => 'GET', 'path' => 'projects/6/contacts', 'data' => []],
    ]);
});

it('refuses a role the dictionary does not give for projects and that source, listing the accepted ones', function (string $role, string $source, string $accepted) {
    DolibarrServer::tool(AddProjectContact::class, ['project_id' => 6, 'contact_id' => 12, 'type_contact' => $role, 'source' => $source])
        ->assertHasErrors(["Unknown role {$role} for an {$source} contact of a project. Accepted: {$accepted}."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with([
    'unknown code' => ['BILLING', 'external', 'PROJECTCONTRIBUTOR, PROJECTLEADER'],
    'task role' => ['TASKEXECUTIVE', 'internal', 'PROJECTCONTRIBUTOR, PROJECTLEADER'],
    'lowercase code' => ['projectleader', 'internal', 'PROJECTCONTRIBUTOR, PROJECTLEADER'],
]);

it('refuses a contact that already has the role', function () {
    $this->dolibarr->respond('GET', 'projects/6/contacts', [$this->contacts]);

    DolibarrServer::tool(AddProjectContact::class, ['project_id' => 6, 'contact_id' => 2, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal'])
        ->assertHasErrors(['The internal contact 2 already has the role PROJECTLEADER on project 6.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'GET']);
});

it('assigns the same ID from the other source or in another role', function (array $arguments) {
    $this->dolibarr->respond('GET', 'projects/6/contacts', [$this->contacts]);

    DolibarrServer::tool(AddProjectContact::class, ['project_id' => 6, 'contact_id' => 2, ...$arguments])->assertOk();

    expect(array_column($this->dolibarr->calls, 'method'))->toContain('POST');
})->with([
    'external' => [['type_contact' => 'PROJECTLEADER', 'source' => 'external']],
    'other role' => [['type_contact' => 'PROJECTCONTRIBUTOR', 'source' => 'internal']],
]);

it('removes and reports the assignment Dolibarr stores for a user that does not exist', function () {
    $dangling = ['source' => 'internal', 'socid' => '-1', 'id' => '999999', 'lastname' => null, 'firstname' => null, 'statuscontact' => null, 'code' => 'PROJECTLEADER', 'status' => 4];

    // The contacts before the assignment, then after it.
    $this->dolibarr = new class extends FakeDolibarrClient {
        public array $contactAnswers = [];

        protected function call(string $method, string $path, array $data): mixed
        {
            if ($method === 'GET' && $path === 'projects/6/contacts') {
                $this->calls[] = ['method' => $method, 'path' => $path, 'data' => $data];

                return array_shift($this->contactAnswers);
            }

            return parent::call($method, $path, $data);
        }
    };
    $this->dolibarr->respond('GET', 'setup/dictionary/contact_types', ADD_PROJECT_CONTACT_TYPES);
    $this->dolibarr->contactAnswers = [[], [$dangling]];
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['projet.creer', 'societe.client.voir']);

    DolibarrServer::tool(AddProjectContact::class, ['project_id' => 6, 'contact_id' => 999999, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal'])
        ->assertHasErrors(['There is no user 999999: nothing was assigned to project 6.']);

    expect(end($this->dolibarr->calls))->toBe(['method' => 'DELETE', 'path' => 'projects/6/contact/999999/PROJECTLEADER', 'data' => []]);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(AddProjectContact::class, ['project_id' => 6, 'contact_id' => 12, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal', ...$arguments])
        ->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'source outside the list' => [['source' => 'user'], 'The source argument must be one of: internal, external.'],
    'role with a path separator' => [['type_contact' => 'PROJECTLEADER/../x'], 'type contact'],
    'contact 0' => [['contact_id' => 0], 'contact id'],
    'project as text' => [['project_id' => 'PJ-1'], 'project id'],
]);

it('reports a project Dolibarr refuses', function () {
    $this->dolibarr->respond('GET', 'projects/6/contacts', new DolibarrApiException('Access not allowed for login jdoe', 403));

    DolibarrServer::tool(AddProjectContact::class, ['project_id' => 6, 'contact_id' => 12, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 403): Access not allowed for login jdoe']);
});
