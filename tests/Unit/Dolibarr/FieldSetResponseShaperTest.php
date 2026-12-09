<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\ResponseShaper;
use App\Dolibarr\DolibarrDates;
use App\Dolibarr\FieldSetResponseShaper;

/**
 * Trimmed GET invoices/{id} answer of Dolibarr 22, from a server in
 * Pacific/Noumea: dates are midnight there.
 *
 * @return array<string, mixed>
 */
function dolibarrInvoice(string $id = '42'): array
{
    return [
        'id' => $id,
        'entity' => '1',
        'ref' => 'FA2411-0042',
        'ref_ext' => null,
        'ref_client' => '',
        'socid' => '12',
        'fk_project' => null,
        'date' => 1730379600,
        'date_lim_reglement' => 1732971600,
        'date_creation' => 1730450000,
        'date_modification' => 1730460000,
        'date_pointoftax' => '',
        'total_ht' => '1000.00000000',
        'total_tva' => '110.00000000',
        'total_ttc' => '1110.00000000',
        'paye' => '0',
        'status' => '1',
        'note_public' => 'Thanks',
        'note_private' => 'Slow payer',
        'online_payment_url' => 'https://erp.example.test/public/payment/newpayment.php?source=invoice&ref=FA2411-0042&securekey=0123456789abcdef',
        'array_options' => ['options_site' => 'Noumea'],
        'linkedObjectsIds' => [],
        'lines' => [
            [
                'id' => '301',
                'rowid' => '301',
                'fk_product' => '5',
                'product_ref' => 'SERV-01',
                'product_label' => 'Consulting',
                'product_type' => '1',
                'description' => 'Consulting, November',
                'qty' => '10',
                'subprice' => '100.00000000',
                'remise_percent' => '0',
                'tva_tx' => '11.000',
                'total_ht' => '1000.00000000',
                'total_tva' => '110.00000000',
                'total_ttc' => '1110.00000000',
                'date_start' => 1730379600,
                'date_end' => '',
                'fk_facture' => $id,
                'special_code' => '0',
                'array_options' => [],
            ],
        ],
    ];
}

/**
 * Line of dolibarrInvoice() as every tier returns it.
 *
 * @return array<string, mixed>
 */
function shapedInvoiceLine(): array
{
    return [
        'id' => '301',
        'fk_product' => '5',
        'product_ref' => 'SERV-01',
        'product_label' => 'Consulting',
        'product_type' => '1',
        'description' => 'Consulting, November',
        'qty' => '10',
        'subprice' => '100.00000000',
        'remise_percent' => '0',
        'tva_tx' => '11.000',
        'total_ht' => '1000.00000000',
        'total_tva' => '110.00000000',
        'total_ttc' => '1110.00000000',
        'date_start' => '2024-11-01T00:00:00+11:00',
        'date_end' => null,
    ];
}

beforeEach(function () {
    $this->shaper = new FieldSetResponseShaper(new DolibarrDates(new DateTimeZone('Pacific/Noumea')));
});

it('is bound to the contract', function () {
    app()->instance(DolibarrDates::class, new DolibarrDates(new DateTimeZone('UTC')));

    expect(app(ResponseShaper::class))->toBeInstanceOf(FieldSetResponseShaper::class);
});

it('keeps the summary fields of every item of a list, with calendar dates', function () {
    $shaped = $this->shaper->shape('invoice', [dolibarrInvoice('42'), dolibarrInvoice('43')]);

    expect($shaped)->toHaveCount(2)
        ->and($shaped[0])->toBe([
            'id' => '42',
            'ref' => 'FA2411-0042',
            'socid' => '12',
            'date' => '2024-11-01',
            'date_lim_reglement' => '2024-12-01',
            'total_ht' => '1000.00000000',
            'total_tva' => '110.00000000',
            'total_ttc' => '1110.00000000',
            'paye' => '0',
            'status' => '1',
        ])
        ->and($shaped[1]['id'])->toBe('43');
});

it('keeps standard fields and reduces lines in the standard tier', function () {
    $shaped = $this->shaper->shape('invoice:standard', dolibarrInvoice());

    expect(array_keys($shaped))->toBe([
        'id', 'ref', 'ref_ext', 'socid', 'fk_project', 'date', 'date_lim_reglement',
        'date_creation', 'date_modification', 'total_ht', 'total_tva', 'total_ttc',
        'paye', 'status', 'note_public', 'lines',
    ])
        ->and($shaped['date_creation'])->toBe('2024-11-01T19:33:20+11:00')
        ->and($shaped['date_modification'])->toBe('2024-11-01T22:20:00+11:00')
        ->and($shaped['lines'])->toBe([shapedInvoiceLine()]);
});

it('keeps every field in the full tier but the payment link, with reduced lines', function () {
    $shaped = $this->shaper->shape('invoice:full', dolibarrInvoice());

    $expected = dolibarrInvoice();
    unset($expected['online_payment_url']);

    expect(array_keys($shaped))->toBe(array_keys($expected))
        ->and($shaped['note_private'])->toBe('Slow payer')
        ->and($shaped['array_options'])->toBe(['options_site' => 'Noumea'])
        ->and($shaped['date'])->toBe('2024-11-01')
        ->and($shaped['date_pointoftax'])->toBeNull()
        ->and($shaped['lines'])->toBe([shapedInvoiceLine()]);
});

it('returns a field kept on request only when the caller names it', function () {
    expect($this->shaper->shape('invoice:full', dolibarrInvoice(), ['id', 'online_payment_url']))
        ->toBe(['id' => '42', 'online_payment_url' => dolibarrInvoice()['online_payment_url']])
        ->and($this->shaper->shape('invoice', dolibarrInvoice(), ['id', 'ref']))->not->toHaveKey('online_payment_url');
});

it('keeps the fields the caller asks for, lines reduced all the same', function () {
    $shaped = $this->shaper->shape('invoice', dolibarrInvoice(), [' ref ', 'lines', '', 'missing']);

    expect($shaped)->toBe([
        'ref' => 'FA2411-0042',
        'lines' => [shapedInvoiceLine()],
    ]);
});

it('falls back to the entity fields when the caller fields are blank', function () {
    expect($this->shaper->shape('invoice', dolibarrInvoice(), ['', ' ']))
        ->toBe($this->shaper->shape('invoice', dolibarrInvoice()));
});

it('reduces the lines of orders but not of an entity without line fields', function () {
    $order = ['id' => '8', 'ref' => 'CO2411-0008', 'lines' => [['id' => '1', 'qty' => '2', 'fk_commande' => '8']]];

    expect($this->shaper->shape('order:standard', $order)['lines'])->toBe([['id' => '1', 'qty' => '2']])
        ->and($this->shaper->shape('order:full', $order)['lines'])->toBe([['id' => '1', 'qty' => '2']])
        ->and($this->shaper->shape('warehouse:standard', $order)['lines'])->toBe($order['lines']);
});

it('shapes third parties', function () {
    $thirdparty = [
        'id' => '12', 'name' => 'Gecka', 'name_alias' => '', 'email' => 'contact@example.test',
        'phone' => '+687 000000', 'address' => '1 rue de la Baie', 'town' => 'Noumea', 'zip' => '98800',
        'country_id' => '1', 'country_code' => 'NC', 'status' => '1', 'client' => '1', 'fournisseur' => '0',
        'code_client' => 'CU2411-00012', 'code_fournisseur' => null, 'idprof1' => '1234567',
        'array_options' => [], 'date_creation' => 1730450000, 'date_modification' => '', 'birth' => 1730379600,
    ];

    expect(array_keys($this->shaper->shape('customer', $thirdparty)))->toBe([
        'id', 'name', 'name_alias', 'email', 'phone', 'town', 'zip', 'country_code',
        'status', 'client', 'fournisseur', 'code_client',
    ])
        ->and($this->shaper->shape('customer', $thirdparty, ['date_creation', 'date_modification', 'birth']))->toBe([
            'date_creation' => '2024-11-01T19:33:20+11:00',
            'date_modification' => null,
            'birth' => '2024-11-01',
        ]);
});

it('leaves untouched the timestamps of fields the entity does not list as dates', function () {
    expect($this->shaper->shape('purchase_price', ['id' => 1, 'date_creation' => 1730450000], ['id', 'date_creation']))
        ->toBe(['id' => 1, 'date_creation' => 1730450000]);
});

it('passes through unknown entities, scalars and nested lists', function () {
    expect($this->shaper->shape('warehouse', ['id' => 1, 'label' => 'Main']))->toBe(['id' => 1, 'label' => 'Main'])
        ->and($this->shaper->shape('invoice', 42))->toBe(42)
        ->and($this->shaper->shape('invoice', null))->toBeNull()
        ->and($this->shaper->shape('invoice', []))->toBe([])
        ->and($this->shaper->shape('invoice', [7, [1, 2]]))->toBe([7, [1, 2]]);
});

it('builds the properties parameter, lines included', function () {
    expect($this->shaper->properties('order'))->toBe('id,ref,ref_client,socid,date,delivery_date,total_ht,total_ttc,status,billed')
        ->and($this->shaper->properties('order:standard'))
        ->toBe('id,ref,ref_ext,ref_client,socid,date,delivery_date,total_ht,total_tva,total_ttc,status,billed,fk_project,lines,date_creation,date_modification')
        ->and($this->shaper->properties('invoice', ['ref', ' total_ttc ', 'lines']))->toBe('ref,total_ttc,lines')
        ->and($this->shaper->properties('invoice', ['lines']))->toBe('lines');
});

it('returns no properties parameter when nothing is filtered', function () {
    expect($this->shaper->properties('invoice:full'))->toBeNull()
        ->and($this->shaper->properties('warehouse'))->toBeNull();
});
