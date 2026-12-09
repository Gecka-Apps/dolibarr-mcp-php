<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Projects\RemoveProjectContact;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['projet.creer', 'societe.client.voir']);

    $contact = $this->dolibarrFixture('project/contacts')[0];
    $this->user = array_replace($contact, ['source' => 'internal', 'id' => '2', 'code' => 'PROJECTLEADER']);
    $this->external = array_replace($contact, ['source' => 'external', 'socid' => '1', 'id' => '5', 'code' => 'PROJECTCONTRIBUTOR']);
});

it('removes the role and returns the remaining contacts', function () {
    $this->dolibarr->respond('GET', 'projects/6/contacts', [$this->user, $this->external]);

    DolibarrServer::tool(RemoveProjectContact::class, ['project_id' => 6, 'contact_id' => 5, 'type_contact' => 'PROJECTCONTRIBUTOR', 'source' => 'external'])
        ->assertOk();

    expect(array_map(fn(array $call): string => "{$call['method']} {$call['path']}", $this->dolibarr->calls))->toBe([
        'GET projects/6/contacts',
        'DELETE projects/6/contact/5/PROJECTCONTRIBUTOR',
        'GET projects/6/contacts',
    ]);
});

it('refuses a role the contact does not have on the project', function (array $arguments, string $message) {
    $this->dolibarr->respond('GET', 'projects/6/contacts', [$this->user, $this->external]);

    DolibarrServer::tool(RemoveProjectContact::class, ['project_id' => 6, ...$arguments])->assertHasErrors([$message]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with([
    'other role' => [['contact_id' => 2, 'type_contact' => 'PROJECTCONTRIBUTOR', 'source' => 'internal'], 'The internal contact 2 does not have the role PROJECTCONTRIBUTOR on project 6.'],
    'other source' => [['contact_id' => 2, 'type_contact' => 'PROJECTLEADER', 'source' => 'external'], 'The external contact 2 does not have the role PROJECTLEADER on project 6.'],
    'not a contact' => [['contact_id' => 9, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal'], 'The internal contact 9 does not have the role PROJECTLEADER on project 6.'],
]);

it('refuses to remove a third-party contact Dolibarr would mistake for a user', function () {
    $twin = array_replace($this->external, ['id' => '2', 'code' => 'PROJECTLEADER']);
    $this->dolibarr->respond('GET', 'projects/6/contacts', [$this->user, $twin]);

    DolibarrServer::tool(RemoveProjectContact::class, ['project_id' => 6, 'contact_id' => 2, 'type_contact' => 'PROJECTLEADER', 'source' => 'external'])
        ->assertHasErrors(['The user 2 also has the role PROJECTLEADER on project 6, and Dolibarr would remove that user instead of the third-party contact. Remove it in Dolibarr itself.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('removes the user when a third-party contact shares its ID and role', function () {
    $twin = array_replace($this->external, ['id' => '2', 'code' => 'PROJECTLEADER']);
    $this->dolibarr->respond('GET', 'projects/6/contacts', [$this->user, $twin]);

    DolibarrServer::tool(RemoveProjectContact::class, ['project_id' => 6, 'contact_id' => 2, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal'])->assertOk();

    expect($this->dolibarr->calls[1]['path'])->toBe('projects/6/contact/2/PROJECTLEADER');
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(RemoveProjectContact::class, ['project_id' => 6, 'contact_id' => 2, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal', ...$arguments])
        ->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing source' => [['source' => null], 'source'],
    'role with a slash' => [['type_contact' => 'A/B'], 'type contact'],
    'role with spaces' => [['type_contact' => 'PROJECT LEADER'], 'type contact'],
    'negative contact' => [['contact_id' => -2], 'contact id'],
]);
