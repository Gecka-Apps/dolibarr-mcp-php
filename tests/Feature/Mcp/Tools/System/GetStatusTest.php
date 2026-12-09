<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\System\GetStatus;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->user = $this->mcpUser();
    $this->actAsMcpUser($this->user);
});

it('returns the version Dolibarr gives the caller and the caller, without the zone or the environment', function () {
    $this->dolibarr->respond('GET', 'status', ['success' => [
        'code' => 200,
        'dolibarr_version' => '23.0.3',
        'access_locked' => '0',
        'environment' => 'non-production',
        'timestamp_now_utc' => 1796163024,
        'timestamp_php_tz' => 'Pacific/Noumea',
        'date_tz' => '2026-12-02 09:10:24',
    ]]);

    $status = DolibarrServer::tool(GetStatus::class)->assertOk()->json();

    expect($status)->toBe([
        'dolibarr_version' => '23.0.3',
        'access_locked' => '0',
        'user' => ['id' => $this->user->dolibarr_id, 'login' => $this->user->login, 'name' => $this->user->name, 'admin' => false],
    ])
        ->and($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => 'status', 'data' => []]]);
});

it('gives a non-administrator the major version Dolibarr 24.0.4 discloses, not the version the server resolved', function () {
    $this->dolibarr->respond('GET', 'status', ['success' => ['code' => 200, 'access_locked' => '0', 'dolibarr_version' => 24]]);

    DolibarrServer::tool(GetStatus::class)->assertOk()->assertSee('"dolibarr_version":24,');
});

it('fails instead of reporting a connection that does not work', function (DolibarrApiException $failure, string $message) {
    $this->dolibarr->respond('GET', 'status', $failure);

    DolibarrServer::tool(GetStatus::class)->assertHasErrors([$message]);
})->with([
    'unreachable' => [new DolibarrApiException('Connection timed out'), 'Dolibarr could not be reached: Connection timed out'],
    'key refused' => [new DolibarrApiException('Unauthorized: Access denied', 401), 'Dolibarr refused the request (HTTP 401): Unauthorized: Access denied'],
]);

it('fails on an answer without a status', function () {
    $this->dolibarr->respond('GET', 'status', ['error' => 'nothing']);

    DolibarrServer::tool(GetStatus::class)->assertHasErrors(['Unexpected answer from Dolibarr (HTTP 200): GET status answered without a status.']);
});

it('takes no argument', function () {
    DolibarrServer::tool(GetStatus::class, ['verbose' => true])->assertHasErrors(['Unknown argument(s): verbose.']);
});
