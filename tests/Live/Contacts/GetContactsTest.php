<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Contacts\GetContacts;
use Illuminate\Support\Str;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->created = [];
});

afterEach(function () {
    foreach ($this->created ?? [] as $id) {
        $this->raw->delete("thirdparties/{$id}");
        fwrite(STDERR, "Live suite: created and deleted third party {$id} with its contacts\n");

        expect(fn() => $this->raw->get("thirdparties/{$id}"))->toThrow(DolibarrApiException::class);
    }
});

/** Sortable contact fields holding text. */
const LIVE_GET_CONTACTS_TEXT_FIELDS = ['lastname', 'firstname', 'email', 'phone_pro', 'phone_mobile', 'poste', 'zip', 'town'];

it('returns a page of contacts in the summary shape', function () {
    $page = $this->callTool(GetContacts::class)->assertOk()->json();

    expect($page['page'])->toBe(1)
        ->and($page['count'])->toBe(count($page['items']))
        ->and($page['count'])->toBeGreaterThan(0)->toBeLessThanOrEqual(20);

    foreach ($page['items'] as $contact) {
        expect(array_diff(array_keys($contact), EntityDefinition::of('contact')->summary()))->toBe([]);
    }
});

it('returns the contacts of one third party only', function () {
    $this->created[] = $socid = (int) $this->raw->post('thirdparties', ['name' => 'MCP live test contacts ' . Str::random(8), 'client' => 1, 'code_client' => '-1']);
    $mine = [
        (int) $this->raw->post('contacts', ['lastname' => 'MCP live test contacts A', 'socid' => $socid]),
        (int) $this->raw->post('contacts', ['lastname' => 'MCP live test contacts B', 'socid' => $socid]),
    ];

    $page = $this->callTool(GetContacts::class, ['socid' => $socid, 'fields' => 'id,socid,lastname'])->assertOk()->json();

    expect(array_map(intval(...), array_column($page['items'], 'id')))->toEqualCanonicalizing($mine)
        ->and(array_unique(array_column($page['items'], 'socid')))->toBe([(string) $socid]);

    fwrite(STDERR, 'Live suite: created contacts ' . implode(', ', $mine) . "\n");
});

it('returns an empty page for a third party without contacts, or unknown', function (bool $known) {
    $socid = 999999999;

    if ($known) {
        $this->created[] = $socid = (int) $this->raw->post('thirdparties', ['name' => 'MCP live test contacts ' . Str::random(8), 'client' => 1, 'code_client' => '-1']);
    }

    $this->callTool(GetContacts::class, ['socid' => $socid])
        ->assertOk()
        ->assertSee('{"count":0,"page":1,"items":[]}');
})->with(['known' => true, 'unknown' => false]);

it('sorts by every sortable field in both directions', function (string $field, string $order) {
    $page = $this->callTool(GetContacts::class, ['sortfield' => $field, 'sortorder' => $order, 'limit' => 25, 'fields' => "id,{$field}"])
        ->assertOk()
        ->json();

    $kind = match (true) {
        in_array($field, LIVE_GET_CONTACTS_TEXT_FIELDS, true) => 'text',
        isset(EntityDefinition::of('contact')->dates()[$field]) => 'date',
        default => 'number',
    };

    expect($page['count'])->toBeGreaterThan(0);
    $this->assertOrdered(array_column($page['items'], $field), $order, $kind, "contacts by {$field}");
})->with(fn(): array => EntityDefinition::of('contact')->sortFields())->with(['ASC', 'DESC']);

it('honours the limit bounds and pages without overlap', function () {
    $one = $this->callTool(GetContacts::class, ['limit' => 1, 'fields' => 'id'])->assertOk()->json();
    $hundred = $this->callTool(GetContacts::class, ['limit' => 100, 'fields' => 'id'])->assertOk()->json();
    $second = $this->callTool(GetContacts::class, ['limit' => 5, 'page' => 2, 'fields' => 'id'])->assertOk()->json();
    $first = $this->callTool(GetContacts::class, ['limit' => 5, 'fields' => 'id'])->assertOk()->json();

    expect($one['count'])->toBe(1)
        ->and($hundred['count'])->toBeGreaterThan(1)->toBeLessThanOrEqual(100)
        ->and(array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id')))->toBe([]);
});

it('returns an empty page past the last one', function () {
    $this->callTool(GetContacts::class, ['page' => 99999])
        ->assertOk()
        ->assertSee('{"count":0,"page":99999,"items":[]}');
});

it('keeps only the requested fields, the private ones included when named', function () {
    $page = $this->callTool(GetContacts::class, ['limit' => 3, 'fields' => 'id,lastname,birthday,phone_perso,date_creation'])->assertOk()->json();

    foreach ($page['items'] as $contact) {
        expect(array_keys($contact))->toEqualCanonicalizing(['id', 'lastname', 'birthday', 'phone_perso', 'date_creation']);
        $this->assertNoRawTimestamps($contact, 'contact');
    }
});

it('refuses the fields Dolibarr does not return, after one call', function () {
    $this->callTool(GetContacts::class, ['limit' => 3, 'fields' => 'id,phone,lastname,nom'])
        ->assertHasErrors(['Unknown field(s): phone, nom.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetContacts::class, $arguments, $message);
})->with([
    'third party 0' => [['socid' => 0], 'socid'],
    'negative third party' => [['socid' => -1], 'socid'],
    'third party list' => [['socid' => '1,2'], 'socid'],
    'third party name' => [['socid' => 'AMNC'], 'socid'],
    'limit 0' => [['limit' => 0], 'limit'],
    'huge limit' => [['limit' => 101], 'limit'],
    'page 0' => [['page' => 0], 'page'],
    'overflowing page' => [['page' => PHP_INT_MAX], 'page'],
    'sort column' => [['sortfield' => 't.lastname'], 'The sortfield argument must be one of:'],
    'sort injection' => [['sortfield' => 'lastname,(select 1)'], 'The sortfield argument must be one of:'],
    'lowercase order' => [['sortorder' => 'desc'], 'The sortorder argument must be one of: ASC, DESC.'],
    'thirdparty_ids' => [['thirdparty_ids' => '1'], 'Unknown argument(s): thirdparty_ids.'],
    'raw filter' => [['sqlfilters' => '(t.rowid:>:0)'], 'Unknown argument(s): sqlfilters.'],
]);
