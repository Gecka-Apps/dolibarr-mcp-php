<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Contracts\VersionResolver;
use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Categories\LinkCategory;
use App\Mcp\Tools\Categories\UnlinkCategory;
use App\Mcp\Tools\Products\AddProductPurchasePrice;
use App\Models\User;
use Tests\Live\Products\DeletesLiveRecords;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveRecords::class);

// A user without the right to see every third party links categories and
// adds supplier prices only for the third parties Dolibarr shows them,
// which Dolibarr itself does not check for category links up to 24.0.1
// nor for supplier prices up to 24.0.4.
beforeEach(function () {
    $this->connectToLiveDolibarr();

    $key = env('DOLIBARR_LIVE_RESTRICTED_KEY');
    $own = array_values(array_filter(array_map(intval(...), explode(',', (string) env('DOLIBARR_LIVE_RESTRICTED_SOCIDS')))));

    if (! is_string($key) || $key === '' || $own === []) {
        $this->markTestSkipped('DOLIBARR_LIVE_RESTRICTED_KEY and DOLIBARR_LIVE_RESTRICTED_SOCIDS are not set.');
    }

    $suffix = strtoupper(bin2hex(random_bytes(4)));
    $this->cleanup = [];
    $this->ownThirdparty = $own[0];
    $this->otherThirdparty = (int) ($this->raw->list('thirdparties', ['limit' => 1, 'mode' => 4, 'properties' => 'id', 'sqlfilters' => '(t.rowid:notin:' . implode(',', $own) . ')'])[0]['id'] ?? 0);

    if ($this->otherThirdparty === 0) {
        $this->markTestSkipped('No supplier outside the third parties of the restricted user.');
    }

    $this->category = $this->raw->post('categories', ['label' => "MCP live test categories customer {$suffix}", 'type' => EntityDefinition::of('category')->types()['customer']]);
    $this->cleanup[] = "categories/{$this->category}";
    $this->productId = $this->raw->post('products', ['ref' => "MCPLIVE-{$suffix}", 'label' => 'MCP live test categories', 'type' => 0]);
    $this->cleanup[] = "products/{$this->productId}";

    $url = (string) env('DOLIBARR_LIVE_URL');
    $this->restrictedClient = app(DolibarrClientFactory::class)->forKey($key, $url);
    $this->restricted = app(IdentityResolver::class)->resolve($key, $url, fresh: true);
    $user = User::factory()->create([
        'dolibarr_id' => $this->restricted->id,
        'login' => $this->restricted->login,
        'api_key' => $key,
        'can_write' => true,
        'can_delete' => true,
    ])->refresh();

    app()->instance(McpContext::class, new McpContext($user, $this->restricted, $this->restrictedClient, app(VersionResolver::class)->resolve($this->restrictedClient, $url)));

    $this->linked = fn(int $thirdparty): array => array_map(intval(...), array_column($this->raw->list("categories/object/customer/{$thirdparty}"), 'id'));
});

afterEach(function () {
    $this->deleteLiveRecords(array_reverse($this->cleanup ?? []));
});

it('runs as a user restricted to their own third parties, holding the rights the tools take', function () {
    expect($this->restricted->admin)->toBeFalse()
        ->and($this->restricted->hasRight('societe.client.voir'))->toBeFalse()
        ->and($this->restricted->hasRights(['categorie.lire', 'societe.creer', 'societe.lire', 'produit.creer']))->toBeTrue()
        ->and(DolibarrServer::tools()->names())->toContain('link_category', 'unlink_category', 'add_product_purchase_price');
});

it('shows Dolibarr lets that user tag a third party hidden from them before 24.0.2', function () {
    if (app(McpContext::class)->version->atLeast('24.0.2')) {
        expect(fn() => $this->restrictedClient->post("categories/{$this->category}/objects/customer/{$this->otherThirdparty}"))
            ->toThrow(DolibarrApiException::class, 'not allowed for login');

        return;
    }

    $this->restrictedClient->post("categories/{$this->category}/objects/customer/{$this->otherThirdparty}");

    expect(($this->linked)($this->otherThirdparty))->toContain($this->category);

    $this->raw->delete("categories/{$this->category}/objects/customer/{$this->otherThirdparty}");
});

it('refuses to link or unlink a third party the user cannot see', function (string $tool) {
    DolibarrServer::tool($tool, ['category_id' => $this->category, 'object_type' => 'customer', 'object_id' => $this->otherThirdparty])
        ->assertHasErrors(["The user cannot see customer {$this->otherThirdparty}"]);

    expect(($this->linked)($this->otherThirdparty))->not->toContain($this->category);
})->with([LinkCategory::class, UnlinkCategory::class]);

it('links and unlinks a third party of the user', function () {
    $arguments = ['category_id' => $this->category, 'object_type' => 'customer', 'object_id' => $this->ownThirdparty];

    DolibarrServer::tool(LinkCategory::class, $arguments)->assertOk();
    expect(($this->linked)($this->ownThirdparty))->toContain($this->category);

    DolibarrServer::tool(UnlinkCategory::class, $arguments)->assertOk();
    expect(($this->linked)($this->ownThirdparty))->not->toContain($this->category);
});

it('refuses a supplier price from a supplier the user cannot see', function () {
    DolibarrServer::tool(AddProductPurchasePrice::class, ['product_id' => $this->productId, 'fourn_id' => $this->otherThirdparty, 'buyprice' => 100, 'ref_fourn' => 'MCPLIVE-SUP', 'tva_tx' => 0])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 403)']);

    expect($this->raw->get("products/{$this->productId}/purchase_prices"))->toBe([]);
});
