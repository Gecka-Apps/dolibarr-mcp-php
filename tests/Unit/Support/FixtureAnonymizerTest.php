<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use Tests\Live\Support\FixtureAnonymizer;

it('replaces the unit prices of a line, which repeat its price', function () {
    $anonymizer = new FixtureAnonymizer();
    $line = $anonymizer->anonymize(['subprice' => '1200.00000000', 'pu_ht' => '1200.00000000', 'pu_ttc' => '1332.00000000', 'multicurrency_pu_ht' => '1200.00000000']);

    expect($line['pu_ht'])->toBe($line['subprice'])->not->toBe('1200.00000000')
        ->and($line['pu_ttc'])->not->toBe('1332.00000000')
        ->and($line['multicurrency_pu_ht'])->toBe($line['subprice'])
        ->and($anonymizer->survivors())->toBe([]);
});

it('replaces every phone number, whatever the key calls it', function (string $key) {
    $anonymizer = new FixtureAnonymizer();

    expect($anonymizer->anonymize([$key => '0687123456'])[$key])->toMatch('/^\+687\d{6}$/');
})->with(['phone', 'phone_pro', 'phone_mobile', 'office_phone', 'office_fax', 'user_mobile', 'personal_mobile', 'fax']);

it('replaces a date of birth, keeping its form', function (mixed $birth, mixed $expected) {
    expect((new FixtureAnonymizer())->anonymize(['birth' => $birth])['birth'])->toBe($expected);
})->with([
    'timestamp' => [482198400, 631195200],
    'digits' => ['482198400', '631195200'],
    'date' => ['1985-04-12', '1990-01-01'],
    'empty' => ['', ''],
]);

it('keeps a reference that repeats the id of its object', function () {
    $anonymizer = new FixtureAnonymizer();

    expect($anonymizer->anonymize(['id' => '1234', 'ref' => '1234']))->toBe(['id' => '1234', 'ref' => '1234'])
        ->and($anonymizer->anonymize(['id' => '1235', 'ref' => 'CU2601-0007'])['ref'])->toBe('REF-0001')
        ->and($anonymizer->survivors())->toBe([]);
});

it('does not take a word of a property name, or a dictionary code, for a surviving value', function () {
    $anonymizer = new FixtureAnonymizer();
    $anonymizer->anonymize([
        ['gender' => 'man', 'source' => 'internal', 'fk_parent_attribute' => 'fk_facture', 'fk_facture' => 7, 'manager' => 3],
        ['element' => 'propal', 'parent_element' => 'propal', 'fk_propal' => 12],
    ]);

    expect($anonymizer->survivors())->toBe([]);
});

it('reports an amount kept under a key it does not know', function () {
    $anonymizer = new FixtureAnonymizer();
    $anonymizer->anonymize(['subprice' => '1200.00000000', 'unknown_unit_value' => '1200.00000000']);

    expect($anonymizer->survivors())->toBe(['1200.00000000']);
});
