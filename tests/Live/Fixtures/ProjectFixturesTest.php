<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\ResponseShaper;
use App\Dolibarr\DolibarrDates;
use App\Mcp\McpContext;
use Tests\Live\Projects\DeletesLiveProjects;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveProjects::class);

beforeEach(function () {
    $this->projects = [];
    $this->connectToRecord();
});

afterEach(function () {
    foreach ($this->projects as $id) {
        $this->deleteLiveProject($id);
    }
});

// Records the answers the project tool tests replay. The test creates two
// projects for the third party of a contact, the latest one with that
// contact and the user of the key as contacts, and records the query of
// get_projects with its default arguments, and the detail and contacts of
// the latest project. Both projects are deleted afterwards.
it('records the project fixtures', function () {
    $contact = $this->raw->list('contacts', ['limit' => 1, 'sortfield' => 't.rowid', 'sqlfilters' => '(t.fk_soc:>:0)', 'properties' => 'id,socid'])[0] ?? null;

    expect($contact)->not->toBeNull('No contact attached to a third party.');

    $start = app(DolibarrDates::class)->timestamp('2026-12-01');

    foreach (['public' => 1, 'private' => 0] as $title => $public) {
        $this->projects[] = (int) $this->raw->post('projects', [
            'ref' => 'auto',
            'title' => "MCP live test projects fixtures {$title}",
            'socid' => (int) $contact['socid'],
            'public' => $public,
            'date_start' => $start,
        ]);
    }

    $id = end($this->projects);
    $this->raw->post("projects/{$id}/contacts", ['fk_socpeople' => McpContext::current()->identity->id, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal']);
    $this->raw->post("projects/{$id}/contacts", ['fk_socpeople' => (int) $contact['id'], 'type_contact' => 'PROJECTCONTRIBUTOR', 'source' => 'external']);

    $this->recordFixtures('project', [
        'list' => $this->raw->list('projects', [
            'limit' => 2,
            'properties' => app(ResponseShaper::class)->properties('project'),
            'sortfield' => 't.rowid',
            'sortorder' => 'DESC',
        ]),
        'detail' => $this->raw->get("projects/{$id}"),
        'contacts' => $this->raw->get("projects/{$id}/contacts"),
    ]);
});
