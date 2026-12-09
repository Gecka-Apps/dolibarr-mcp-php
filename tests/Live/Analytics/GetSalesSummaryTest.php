<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\DolibarrDates;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Analytics\GetSalesSummary;
use Carbon\CarbonImmutable;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->requireLiveDatabase();
});

/**
 * Customer invoices dated within the period, as the REST API lists them.
 *
 * @return list<array<string, mixed>>
 */
function getSalesSummaryRestInvoices(DolibarrClient $client, string $from, string $to): array
{
    $invoices = [];

    for ($page = 0; ; $page++) {
        $batch = $client->list('invoices', [
            'limit' => 100,
            'page' => $page,
            'sortfield' => 't.rowid',
            'sqlfilters' => "(t.datef:>=:'{$from}') and (t.datef:<=:'{$to}')",
            'properties' => 'id,type,status,statut,close_code,total_ht,total_tva,total_ttc,date,socid',
        ]);
        array_push($invoices, ...$batch);

        if (count($batch) < 100) {
            return $invoices;
        }
    }
}

/**
 * Whether Dolibarr counts deposit invoices as sales, per the REST API.
 */
function getSalesSummaryDepositsCounted(DolibarrClient $client): bool
{
    try {
        $value = (string) $client->get('setup/conf/FACTURE_DEPOSITS_ARE_JUST_PAYMENTS');
    } catch (DolibarrApiException $e) {
        if ($e->status !== 400) {
            throw $e;
        }

        $value = '';
    }

    return $value === '' || $value === '0';
}

/**
 * Whether an invoice of the REST API is counted by the Dolibarr invoice
 * statistics, drafts left out.
 *
 * @param  array<string, mixed>  $invoice
 */
function getSalesSummaryCounted(array $invoice, bool $deposits): bool
{
    $status = (int) ($invoice['status'] ?? $invoice['statut']);

    return $status > 0
        && ! ($status === 3 && $invoice['close_code'] === 'replaced')
        && in_array((int) $invoice['type'], $deposits ? [0, 1, 2, 3, 5] : [0, 1, 2, 5], true);
}

it('matches, month by month, the invoices the REST API lists', function () {
    $summary = $this->callTool(GetSalesSummary::class, ['period_months' => 240])->assertOk()->json();
    $deposits = getSalesSummaryDepositsCounted($this->raw);
    $dates = app(DolibarrDates::class);
    $expected = [];

    foreach (getSalesSummaryRestInvoices($this->raw, $summary['from'], $summary['to']) as $invoice) {
        if (! getSalesSummaryCounted($invoice, $deposits)) {
            continue;
        }

        $month = substr((string) $dates->date($invoice['date']), 0, 7);
        $expected[$month]['nb_invoices'] = ($expected[$month]['nb_invoices'] ?? 0) + 1;
        $expected[$month]['customers'][$invoice['socid']] = true;

        foreach (['total_ht', 'total_tva', 'total_ttc'] as $total) {
            $expected[$month][$total] = ($expected[$month][$total] ?? 0) + (float) $invoice[$total];
        }
    }

    expect($summary['includes_deposits'])->toBe($deposits)
        ->and($expected)->not->toBe([], 'No invoice to compare with.');

    foreach ($summary['items'] as $period) {
        $month = $expected[$period['period']] ?? ['nb_invoices' => 0, 'customers' => [], 'total_ht' => 0, 'total_tva' => 0, 'total_ttc' => 0];

        expect($period['nb_invoices'])->toBe($month['nb_invoices'], "Invoices of {$period['period']}.")
            ->and($period['nb_customers'])->toBe(count($month['customers']), "Customers of {$period['period']}.")
            ->and($period['total_ht'])->toEqualWithDelta($month['total_ht'], 0.05, "Total of {$period['period']}.")
            ->and($period['total_tva'])->toEqualWithDelta($month['total_tva'], 0.05, "VAT of {$period['period']}.")
            ->and($period['total_ttc'])->toEqualWithDelta($month['total_ttc'], 0.05, "Total with VAT of {$period['period']}.");
    }

    expect(array_sum(array_column($summary['items'], 'nb_invoices')))->toBe(array_sum(array_column($expected, 'nb_invoices')));
});

it('refuses invalid arguments before querying the database', function (array $arguments, string $message) {
    $this->callTool(GetSalesSummary::class, $arguments)->assertHasErrors([$message]);
})->with([
    'no month' => [['period_months' => 0], 'period months'],
    'negative months' => [['period_months' => -3], 'period months'],
    'too many months' => [['period_months' => 1000], 'period months'],
    'unknown grouping' => [['group_by' => 'week'], 'The group_by argument must be one of: month, year.'],
    'unknown argument' => [['months' => 12], 'Unknown argument(s): months.'],
]);

it('lists every period of the window, the cut ones flagged partial', function (int $months, string $groupBy) {
    $summary = $this->callTool(GetSalesSummary::class, ['period_months' => $months, 'group_by' => $groupBy])->assertOk()->json();

    $from = CarbonImmutable::parse($summary['from']);
    $to = CarbonImmutable::parse($summary['to']);
    $format = $groupBy === 'year' ? 'Y' : 'Y-m';
    $items = $summary['items'];

    expect($items[0]['period'])->toBe($to->format($format))
        ->and(end($items)['period'])->toBe($from->format($format))
        ->and($items[0]['partial'])->toBe(! $to->isSameDay($to->endOf($groupBy)))
        ->and(end($items)['partial'])->toBe(! $from->isSameDay($from->startOf($groupBy)))
        ->and(array_column(array_slice($items, 1, -1), 'partial'))->each->toBeFalse();

    foreach ($items as $i => $period) {
        expect($period['nb_invoices'])->toBeInt()->toBeGreaterThanOrEqual(0)
            ->and($period['total_ttc'])->toBeNumeric();

        if ($i > 0) {
            expect($period['period'])->toBe(CarbonImmutable::createFromFormat("!{$format}", $items[$i - 1]['period'])->sub($groupBy, 1)->format($format));
        }
    }
})->with([[12, 'month'], [36, 'year'], [1, 'month']]);
