<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Invoices\GetPaymentModes;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

it('lists the active payment modes for customers with their id, code and label', function () {
    $result = $this->callTool(GetPaymentModes::class)->assertOk()->json();
    $dictionary = $this->raw->list('setup/dictionary/payment_types', ['limit' => 100]);
    $customer = array_values(array_filter($dictionary, fn(array $mode): bool => $mode['type'] !== '1'));

    expect($result['count'])->toBe(count($customer))->toBeGreaterThan(0)
        ->and(array_column($result['items'], 'code'))->toBe(array_column($customer, 'code'));

    foreach ($result['items'] as $mode) {
        expect(array_keys($mode))->toBe(['id', 'code', 'label'])
            ->and($mode['id'])->toBeInt()->toBeGreaterThan(0);
    }
});

it('takes no argument', function () {
    $this->assertRefusedLocally(GetPaymentModes::class, ['active' => 0], 'Unknown argument(s): active.');
});
