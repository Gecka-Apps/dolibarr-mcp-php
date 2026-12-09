<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Contracts\VersionResolver;
use App\Mcp\McpContext;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Accounting\GetAccountingJournals;
use App\Mcp\Tools\Accounting\GetChartOfAccounts;
use App\Mcp\Tools\Accounting\GetLedgerEntries;
use App\Mcp\Tools\Accounting\GetTrialBalance;
use App\Mcp\Tools\Analytics\GetLowStockProducts;
use App\Mcp\Tools\Analytics\GetSalesSummary;
use App\Mcp\Tools\Analytics\GetTopSellingProducts;
use App\Models\User;
use Laravel\Mcp\Request;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

/** Tools reading the Dolibarr database directly. */
const RESTRICTED_USER_DATABASE_TOOLS = [
    GetLedgerEntries::class,
    GetTrialBalance::class,
    GetChartOfAccounts::class,
    GetAccountingJournals::class,
    GetSalesSummary::class,
    GetTopSellingProducts::class,
    GetLowStockProducts::class,
];

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->requireLiveDatabase();

    $key = env('DOLIBARR_LIVE_RESTRICTED_KEY');

    if (! is_string($key) || $key === '') {
        $this->markTestSkipped('DOLIBARR_LIVE_RESTRICTED_KEY is not set.');
    }

    $url = (string) env('DOLIBARR_LIVE_URL');
    $client = app(DolibarrClientFactory::class)->forKey($key, $url);
    $this->restricted = app(IdentityResolver::class)->resolve($key, $url, fresh: true);

    $user = User::factory()->create([
        'dolibarr_id' => $this->restricted->id,
        'login' => $this->restricted->login,
        'api_key' => $key,
        'can_write' => true,
        'can_delete' => true,
        'can_sql' => true,
        'can_accounting' => true,
    ])->refresh();

    app()->instance(McpContext::class, new McpContext($user, $this->restricted, $client, app(VersionResolver::class)->resolve($client, $url)));
});

it('runs as a user restricted to their own third parties', function () {
    expect($this->restricted->admin)->toBeFalse()
        ->and($this->restricted->hasRight('societe.client.voir'))->toBeFalse()
        ->and($this->restricted->hasRight('facture.lire'))->toBeTrue('The restricted user should hold the invoice right for the test to mean something.');
});

it('offers no database tool to that user, whatever MCP permissions they hold', function () {
    $listed = DolibarrServer::tools()->names();

    expect($listed)->not->toBe([], 'The restricted user is offered no tool at all.');

    foreach (RESTRICTED_USER_DATABASE_TOOLS as $tool) {
        expect($listed)->not->toContain(app($tool)->name());
    }
});

it('refuses a direct call to each database tool from that user', function (string $tool) {
    $response = app($tool)->handle(new Request());

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toContain('is not available to the current user');
})->with(RESTRICTED_USER_DATABASE_TOOLS);
