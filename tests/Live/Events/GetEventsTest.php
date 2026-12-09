<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\EntityDefinition;
use App\Mcp\McpContext;
use App\Mcp\Tools\Events\GetEvents;
use App\Models\User;
use Tests\Live\Support\InteractsWithLiveDolibarr;
use Tests\Live\Support\RecordingClient;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    // Act as the restricted user of DOLIBARR_LIVE_RESTRICTED_KEY, a sales
    // representative without the right to see every third party, and
    // return the third parties it represents.
    $this->connectAsRestrictedUser = function (): array {
        $key = env('DOLIBARR_LIVE_RESTRICTED_KEY');

        if (! is_string($key) || $key === '') {
            $this->markTestSkipped('DOLIBARR_LIVE_RESTRICTED_KEY is not set.');
        }

        $identity = app(IdentityResolver::class)->resolve($key, env('DOLIBARR_LIVE_URL'), fresh: true);
        $user = User::factory()->create(['dolibarr_id' => $identity->id, 'login' => $identity->login, 'api_key' => $key])->refresh();
        $this->dolibarr = new RecordingClient(app(DolibarrClientFactory::class)->forKey($key, env('DOLIBARR_LIVE_URL')));
        app()->instance(McpContext::class, new McpContext($user, $identity, $this->dolibarr, McpContext::current()->version));

        expect($identity->hasRight('societe.client.voir'))->toBeFalse();

        return array_map(trim(...), explode(',', (string) env('DOLIBARR_LIVE_RESTRICTED_SOCIDS')));
    };
});

/** Sortable event fields holding text. */
const LIVE_GET_EVENTS_TEXT_FIELDS = ['code', 'label', 'elementtype'];

/** Element type stored on the events of each object type, null for those matched on another column. */
const LIVE_GET_EVENTS_ELEMENT_TYPES = [
    'contract' => 'contract', 'invoice' => 'invoice', 'order' => 'order', 'product' => 'product', 'project' => null,
    'proposal' => 'propal', 'supplier_invoice' => 'invoice_supplier', 'supplier_order' => 'order_supplier',
    'thirdparty' => null, 'ticket' => 'ticket',
];

it('returns the most recent events first, in the summary shape, without the email bodies', function () {
    $page = $this->callTool(GetEvents::class)->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0);
    $this->assertOrdered(array_column($page['items'], 'datep'), 'DESC', 'date', 'events by default');

    foreach ($page['items'] as $event) {
        expect(array_diff(array_keys($event), EntityDefinition::of('event')->summary()))->toBe([]);
        $this->assertNoRawTimestamps($event, 'event');
    }
});

it('returns the history of one record of every object type', function (string $type) {
    $element = LIVE_GET_EVENTS_ELEMENT_TYPES[$type];
    $column = match ($type) {
        'thirdparty' => 'socid',
        'project' => 'fk_project',
        default => 'elementid',
    };
    $filter = match ($type) {
        'thirdparty' => '(t.fk_soc:>:0)',
        'project' => '(t.fk_project:>:0)',
        default => "(t.elementtype:=:'{$element}')",
    };
    $sample = $this->raw->list('agendaevents', ['limit' => 1, 'sqlfilters' => $filter, 'properties' => 'id,socid,fk_project,elementid,elementtype']);

    if ($sample === []) {
        $this->markTestSkipped("No {$type} event on this instance.");
    }

    $id = (int) $sample[0][$column];
    $page = $this->callTool(GetEvents::class, ['object_type' => $type, 'object_id' => $id, 'limit' => 100, 'fields' => 'id,elementtype,elementid,socid,fk_project'])->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0)
        ->and(array_unique(array_column($page['items'], $column)))->toBe([(string) $id]);

    if ($element !== null) {
        expect(array_values(array_unique(array_column($page['items'], 'elementtype'))))->toBe([$element]);
    }
})->with(array_keys(LIVE_GET_EVENTS_ELEMENT_TYPES));

it('keeps the events of one code', function () {
    $page = $this->callTool(GetEvents::class, ['code' => 'AC_BILL_VALIDATE', 'limit' => 50, 'fields' => 'id,code'])->assertOk()->json();

    expect(array_values(array_unique(array_column($page['items'], 'code'))))->toBeIn([[], ['AC_BILL_VALIDATE']]);
});

it('returns the email body and the blind copies only when named', function () {
    $named = $this->callTool(GetEvents::class, ['code' => 'AC_BILL_SENTBYMAIL', 'limit' => 3, 'fields' => 'id,note_private,email_tobcc'])->assertOk()->json();
    $default = $this->callTool(GetEvents::class, ['code' => 'AC_BILL_SENTBYMAIL', 'limit' => 3])->assertOk()->json();

    if ($named['count'] === 0) {
        $this->markTestSkipped('No invoice email event on this instance.');
    }

    expect($named['items'][0])->toHaveKeys(['note_private', 'email_tobcc'])
        ->and($default['items'][0])->not->toHaveKeys(['note_private', 'email_tobcc'])
        ->and($default['items'][0])->toHaveKeys(['email_to', 'email_subject']);
});

it('returns only the events of the caller when the caller may read only their own', function () {
    $context = McpContext::current();
    $identity = $context->identity;
    $restricted = new DolibarrIdentity($identity->id, $identity->login, $identity->name, $identity->email, $identity->admin, array_values(array_diff($identity->rights, ['agenda.allactions.read'])));
    app()->instance(McpContext::class, new McpContext($context->user, $restricted, $context->client, $context->version));

    $page = $this->callTool(GetEvents::class, ['limit' => 100, 'fields' => 'id,userownerid'])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data']['user_ids'])->toBe($identity->id)
        ->and(array_values(array_unique(array_column($page['items'], 'userownerid'))))->toBeIn([[], [(string) $identity->id]]);
});

it('keeps a restricted sales representative to the events of their third parties', function () {
    $socids = ($this->connectAsRestrictedUser)();
    $page = $this->callTool(GetEvents::class, ['limit' => 100, 'fields' => 'id,socid'])->assertOk()->json();

    expect(array_values(array_diff(array_filter(array_unique(array_column($page['items'], 'socid'))), $socids)))->toBe([]);

    $outside = (int) collect($this->raw->list('agendaevents', ['limit' => 100, 'properties' => 'socid', 'sqlfilters' => '(t.fk_soc:>:0)']))
        ->pluck('socid')
        ->first(fn(string $socid): bool => ! in_array($socid, $socids, true));

    if ($outside === 0) {
        $this->markTestSkipped('No event of a third party outside those of the restricted user.');
    }

    $this->callTool(GetEvents::class, ['object_type' => 'thirdparty', 'object_id' => $outside])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
});

it('sorts by every sortable field in both directions', function (string $field, string $order) {
    $page = $this->callTool(GetEvents::class, ['sortfield' => $field, 'sortorder' => $order, 'limit' => 25, 'fields' => "id,{$field}"])->assertOk()->json();

    $kind = match (true) {
        in_array($field, LIVE_GET_EVENTS_TEXT_FIELDS, true) => 'text',
        isset(EntityDefinition::of('event')->dates()[$field]) => 'date',
        default => 'number',
    };

    expect($page['count'])->toBeGreaterThan(0);
    $this->assertOrdered(array_column($page['items'], $field), $order, $kind, "events by {$field}");
})->with(fn(): array => EntityDefinition::of('event')->sortFields())->with(['ASC', 'DESC']);

it('refuses what would shape the filter, before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetEvents::class, $arguments, $message);
})->with([
    'type without id' => [['object_type' => 'invoice'], 'object_type and object_id must be given together.'],
    'id without type' => [['object_id' => 1], 'object_type and object_id must be given together.'],
    'French element' => [['object_type' => 'facture', 'object_id' => 1], 'The object_type argument must be one of: '],
    'raw element' => [['object_type' => 'invoice_supplier', 'object_id' => 1], 'The object_type argument must be one of: '],
    'id 0' => [['object_type' => 'invoice', 'object_id' => 0], 'object id'],
    'id injection' => [['object_type' => 'invoice', 'object_id' => '1) or (t.id:>:0'], 'object id'],
    'code injection' => [['code' => "AC_BILL_VALIDATE') or (t.id:>:0"], 'code'],
    'code with a wildcard' => [['code' => 'AC_%'], 'code'],
    'code too long' => [['code' => str_repeat('A', 51)], 'code'],
    'sort column' => [['sortfield' => 't.datep'], 'The sortfield argument must be one of: '],
    'owner filter' => [['user_ids' => '1'], 'Unknown argument(s): user_ids.'],
    'limit 0' => [['limit' => 0], 'limit'],
    'negative page' => [['page' => -1], 'page'],
]);

it('returns an empty page for a record without events and past the last page', function () {
    $this->callTool(GetEvents::class, ['object_type' => 'invoice', 'object_id' => 99999999])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
    $this->callTool(GetEvents::class, ['page' => 999999])->assertOk()->assertSee('{"count":0,"page":999999,"items":[]}');
});

it('refuses the fields Dolibarr does not return', function () {
    $this->callTool(GetEvents::class, ['limit' => 3, 'fields' => 'id,bogus'])->assertHasErrors(['Unknown field(s): bogus.']);
});
