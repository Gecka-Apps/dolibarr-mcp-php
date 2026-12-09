<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Entities\User;
use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Users\GetUsers;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

/** Sortable user fields holding text. */
const LIVE_GET_USERS_TEXT_FIELDS = ['login', 'firstname', 'lastname', 'email'];

it('returns a page of users reduced to their identity', function () {
    $page = $this->callTool(GetUsers::class)->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0);

    foreach ($page['items'] as $user) {
        expect(array_keys($user))->toEqualCanonicalizing(User::IDENTITY);
    }
});

it('returns every available field when named, and nothing else', function () {
    $available = EntityDefinition::of('user')->available();
    $page = $this->callTool(GetUsers::class, ['fields' => implode(',', $available), 'limit' => 100])->assertOk()->json();

    foreach ($page['items'] as $user) {
        expect(array_diff(array_keys($user), $available))->toBe([]);
        $this->assertNoRawTimestamps($user, 'user');
    }
});

it('refuses every personal or secret field Dolibarr returns, before calling it', function (string $field) {
    $this->assertRefusedLocally(GetUsers::class, ['fields' => "id,{$field}"], "Field(s) not available for users: {$field}.");
})->with([
    'iplastlogin', 'ippreviouslogin', 'datelastlogin', 'datepreviouslogin', 'personal_email', 'personal_mobile', 'birth',
    'signature', 'salary', 'salaryextra', 'thm', 'tjm', 'weeklyhours', 'pass_crypted', 'pass', 'api_key', 'clicktodial_login',
    'clicktodial_url', 'email_oauth2', 'rights', 'national_registration_number', 'address', 'zip', 'town', 'ref_employee',
    'accountancy_code', 'user_group_list',
]);

it('sorts by every sortable field in both directions', function (string $field, string $order) {
    $page = $this->callTool(GetUsers::class, ['sortfield' => $field, 'sortorder' => $order, 'limit' => 50, 'fields' => "id,{$field}"])->assertOk()->json();

    $kind = match (true) {
        in_array($field, LIVE_GET_USERS_TEXT_FIELDS, true) => 'text',
        isset(EntityDefinition::of('user')->dates()[$field]) => 'date',
        default => 'number',
    };

    $this->assertOrdered(array_column($page['items'], $field), $order, $kind, "users by {$field}");
})->with(fn(): array => EntityDefinition::of('user')->sortFields())->with(['ASC', 'DESC']);

it('refuses the oracle sort columns and raw filters before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetUsers::class, $arguments, $message);
})->with([
    'password column' => [['sortfield' => 'pass_crypted'], 'The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('user')->sortFields()) . '.'],
    'API key column' => [['sortfield' => 'api_key'], 'The sortfield argument must be one of: '],
    'SQL column' => [['sortfield' => 't.api_key'], 'The sortfield argument must be one of: '],
    'filter' => [['sqlfilters' => "(t.api_key:like:'%')"], 'Unknown argument(s): sqlfilters.'],
    'user ids' => [['user_ids' => '1,2'], 'Unknown argument(s): user_ids.'],
    'limit 0' => [['limit' => 0], 'limit'],
    'overflowing page' => [['page' => PHP_INT_MAX], 'page'],
]);

it('honours the limit and returns an empty page past the last one', function () {
    expect($this->callTool(GetUsers::class, ['limit' => 1])->assertOk()->json()['count'])->toBe(1);

    $this->callTool(GetUsers::class, ['page' => 99999])->assertOk()->assertSee('{"count":0,"page":99999,"items":[]}');
});
