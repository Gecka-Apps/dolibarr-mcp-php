<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\DolibarrDates;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Analytics\GetTopSellingProducts;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->requireLiveDatabase();
});

/**
 * Totals per product of the invoice lines the REST API lists over the
 * period, with the invoice selection of the Dolibarr statistics and credit
 * notes subtracting their quantities, ranked like the tool.
 *
 * @param  list<int>|null  $products  Products to keep, all when null
 * @return list<array{id: int, qty_sold: float, nb_invoices: int, total_ht: float}>
 */
function getTopSellingProductsFromRest(DolibarrClient $client, string $from, string $to, string $sortBy, ?array $products = null): array
{
    try {
        $value = (string) $client->get('setup/conf/FACTURE_DEPOSITS_ARE_JUST_PAYMENTS');
    } catch (DolibarrApiException $e) {
        $value = $e->status === 400 ? '' : throw $e;
    }

    $types = $value === '' || $value === '0' ? [0, 1, 2, 3, 5] : [0, 1, 2, 5];
    $totals = [];

    for ($page = 0; ; $page++) {
        $batch = $client->list('invoices', [
            'limit' => 100,
            'page' => $page,
            'sortfield' => 't.rowid',
            'sqlfilters' => "(t.datef:>=:'{$from}') and (t.datef:<=:'{$to}')",
            'properties' => 'id,type,status,statut,close_code,lines',
        ]);

        foreach ($batch as $invoice) {
            $status = (int) ($invoice['status'] ?? $invoice['statut']);

            if ($status <= 0 || ($status === 3 && $invoice['close_code'] === 'replaced') || ! in_array((int) $invoice['type'], $types, true)) {
                continue;
            }

            foreach ($invoice['lines'] ?? [] as $line) {
                $product = (int) ($line['fk_product'] ?? 0);

                if ($product <= 0 || ($products !== null && ! in_array($product, $products, true))) {
                    continue;
                }

                $totals[$product]['id'] = $product;
                $totals[$product]['qty_sold'] = ($totals[$product]['qty_sold'] ?? 0) + ((int) $invoice['type'] === 2 ? -1 : 1) * (float) $line['qty'];
                $totals[$product]['total_ht'] = ($totals[$product]['total_ht'] ?? 0) + (float) $line['total_ht'];
                $totals[$product]['invoices'][$invoice['id']] = true;
            }
        }

        if (count($batch) < 100) {
            break;
        }
    }

    $ranked = array_map(fn(array $product): array => [
        'id' => $product['id'],
        'qty_sold' => round($product['qty_sold'], 4),
        'nb_invoices' => count($product['invoices']),
        'total_ht' => round($product['total_ht'], 2),
    ], array_values($totals));

    usort($ranked, fn(array $a, array $b): int => [$b[$sortBy], $a['id']] <=> [$a[$sortBy], $b['id']]);

    return $ranked;
}

it('refuses invalid arguments', function (array $arguments, string $message) {
    $this->callTool(GetTopSellingProducts::class, $arguments)->assertHasErrors([$message]);
})->with([
    'no month' => [['period_months' => 0], 'period months'],
    'too many months' => [['period_months' => 241], 'period months'],
    'unknown ranking' => [['sort_by' => 'margin'], 'The sort_by argument must be one of: quantity, revenue.'],
    'category zero' => [['category_id' => 0], 'category id'],
    'category not a number' => [['category_id' => 'books'], 'category id'],
    'no limit' => [['limit' => 0], 'limit'],
    'limit too high' => [['limit' => 101], 'limit'],
    'paging not offered' => [['page' => 2], 'Unknown argument(s): page.'],
]);

it('ranks the products as the invoice lines of the REST API add up', function (string $sortBy) {
    $top = $this->callTool(GetTopSellingProducts::class, ['period_months' => 240, 'sort_by' => $sortBy, 'limit' => 25])->assertOk()->json();
    $key = $sortBy === 'quantity' ? 'qty_sold' : 'total_ht';
    $expected = getTopSellingProductsFromRest($this->raw, $top['from'], $top['to'], $key);

    expect($top)->toMatchArray(['period_months' => 240, 'sort_by' => $sortBy, 'category_id' => null, 'count' => min(25, count($expected)), 'has_more' => count($expected) > 25])
        ->and($top['count'])->toBeGreaterThan(0);

    foreach ($top['items'] as $i => $product) {
        expect($product['id'])->toBe($expected[$i]['id'], "Rank {$i}.")
            ->and($product['qty_sold'])->toEqualWithDelta($expected[$i]['qty_sold'], 0.0001)
            ->and($product['nb_invoices'])->toBe($expected[$i]['nb_invoices'])
            ->and($product['total_ht'])->toEqualWithDelta($expected[$i]['total_ht'], 0.05)
            ->and($product['type'])->toBeIn(['product', 'service']);
    }
})->with(['quantity', 'revenue']);

it('keeps the products of a category only', function () {
    $category = collect($this->raw->list('categories', ['type' => 'product', 'limit' => 100]))
        ->map(fn(array $category): array => [
            'id' => (int) $category['id'],
            'products' => array_map(fn(array $product): int => (int) $product['id'], $this->raw->list("categories/{$category['id']}/objects", ['type' => 'product'])),
        ])
        ->sortByDesc(fn(array $category): int => count($category['products']))
        ->first();

    if ($category === null || $category['products'] === []) {
        $this->markTestSkipped('No product category with products on this instance.');
    }

    $top = $this->callTool(GetTopSellingProducts::class, ['period_months' => 240, 'category_id' => $category['id'], 'limit' => 100])->assertOk()->json();
    $expected = getTopSellingProductsFromRest($this->raw, $top['from'], $top['to'], 'qty_sold', $category['products']);

    expect($top['category_id'])->toBe($category['id'])
        ->and(array_column($top['items'], 'id'))->toBe(array_slice(array_column($expected, 'id'), 0, 100))
        ->and($top['items'])->each(fn($product) => $product->id->toBeIn($category['products']));
});

it('answers a category without sales with no products', function () {
    $top = $this->callTool(GetTopSellingProducts::class, ['category_id' => 999_999_999])->assertOk()->json();

    expect($top)->toMatchArray(['category_id' => 999_999_999, 'count' => 0, 'has_more' => false, 'items' => []]);
});

it('looks back from today in the time zone of the Dolibarr server', function () {
    $top = $this->callTool(GetTopSellingProducts::class, ['period_months' => 1])->assertOk()->json();

    expect($top['to'])->toBe(app(DolibarrDates::class)->today()->toDateString())
        ->and($top['from'])->toBe(app(DolibarrDates::class)->today()->subMonthNoOverflow()->addDay()->toDateString());
});
