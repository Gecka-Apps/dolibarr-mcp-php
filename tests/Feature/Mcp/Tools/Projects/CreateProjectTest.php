<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Projects\CreateProject;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['projet.creer', 'societe.client.voir']);
});

it('publishes the arguments it takes, the title required, no status', function () {
    $schema = DolibarrServer::tools()->definition('create_project')['inputSchema'];

    expect($schema['required'])->toBe(['title'])
        ->and(array_keys($schema['properties']))->toBe(['title', 'ref', 'description', 'socid', 'public', 'date_start', 'date_end']);
});

it('creates a numbered draft project', function () {
    $this->dolibarr->respond('POST', 'projects', 12);

    DolibarrServer::tool(CreateProject::class, ['title' => 'Website'])->assertOk()->assertSee('{"id":12}');

    expect($this->dolibarr->calls)->toBe([['method' => 'POST', 'path' => 'projects', 'data' => ['title' => 'Website', 'ref' => 'auto']]]);
});

it('sends the optional fields, the dates as midnight in the zone of the Dolibarr server', function () {
    DolibarrServer::tool(CreateProject::class, [
        'title' => 'Website',
        'ref' => 'PJ-WEB',
        'description' => 'New site',
        'socid' => 7,
        'public' => true,
        'date_start' => '2026-12-01',
        'date_end' => '2027-03-31',
    ])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toBe([
        'title' => 'Website',
        'ref' => 'PJ-WEB',
        'description' => 'New site',
        'socid' => 7,
        'date_start' => 1796043600,
        'date_end' => 1806411600,
        'public' => 1,
    ]);
});

it('creates a private project when asked', function () {
    DolibarrServer::tool(CreateProject::class, ['title' => 'Website', 'public' => false])->assertOk();

    expect($this->dolibarr->calls[0]['data']['public'])->toBe(0);
});

it('reads the third party first for a caller restricted to their own third parties', function () {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['projet.creer']);
    $this->dolibarr->respond('GET', 'thirdparties/7', ['id' => '7'])->respond('POST', 'projects', 12);

    DolibarrServer::tool(CreateProject::class, ['title' => 'Website', 'socid' => 7])->assertOk()->assertSee('{"id":12}');

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['thirdparties/7', 'projects']);
});

it('refuses a third party the restricted caller may not see', function (int $status) {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['projet.creer']);
    $this->dolibarr->respond('GET', 'thirdparties/7', new DolibarrApiException('Forbidden', $status));

    DolibarrServer::tool(CreateProject::class, ['title' => 'Website', 'socid' => 7])
        ->assertHasErrors(['Third party 7 does not exist or is not visible to you.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with([403, 404]);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(CreateProject::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no title' => [['ref' => 'PJ-1'], 'title'],
    'blank title' => [['title' => '  '], 'title'],
    'title longer than its column' => [['title' => str_repeat('x', 256)], 'title'],
    'ref longer than its column' => [['title' => 'A', 'ref' => str_repeat('x', 51)], 'ref'],
    'date in another format' => [['title' => 'A', 'date_start' => '01/12/2026'], 'date start'],
    'impossible date' => [['title' => 'A', 'date_end' => '2026-02-30'], 'date end'],
    'end before start' => [['title' => 'A', 'date_start' => '2026-12-02', 'date_end' => '2026-12-01'], 'The end date comes before the start date.'],
    'third party 0' => [['title' => 'A', 'socid' => 0], 'socid'],
    'public as text' => [['title' => 'A', 'public' => 'yes'], 'public'],
    'status' => [['title' => 'A', 'status' => 1], 'Unknown argument(s): status.'],
]);

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('POST', 'projects', new DolibarrApiException('Error creating project', 500));

    DolibarrServer::tool(CreateProject::class, ['title' => 'Website'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 500): Error creating project']);
});
