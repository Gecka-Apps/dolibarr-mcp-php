<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Events\GetEvents;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['agenda.myactions.read', 'agenda.allactions.read']);
});

it('requests the most recent events first with the summary properties', function () {
    $this->dolibarr->respond('GET', 'agendaevents', $this->dolibarrFixture('event/list-summary'));

    $page = DolibarrServer::tool(GetEvents::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'agendaevents',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.datep',
            'sortorder' => 'DESC',
            'properties' => 'id,datep,code,label,elementtype,elementid,socid,fk_project,userownerid,percentage,email_to,email_subject',
        ],
    ]])
        ->and($page['count'])->toBe(3);

    foreach ($page['items'] as $event) {
        expect($event['datep'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+11:00$/');
    }
});

it('leaves out the body and the blind copies of an email unless they are named', function () {
    $this->dolibarr->respond('GET', 'agendaevents', $this->dolibarrFixture('event/list'));

    $default = DolibarrServer::tool(GetEvents::class)->assertOk();
    $default->assertDontSee('note_private')->assertDontSee('email_tobcc')->assertSee('"email_to":"contact1@example.test"');

    $named = DolibarrServer::tool(GetEvents::class, ['fields' => 'id,note_private,email_tobcc'])->assertOk()->json();

    expect($named['items'][0])->toBe(['id' => $this->dolibarrFixture('event/list')[0]['id'], 'note_private' => 'Note private 1', 'email_tobcc' => null]);
});

it('builds the filter of one record from the enumeration and the integer', function (string $type, string $filter) {
    DolibarrServer::tool(GetEvents::class, ['object_type' => $type, 'object_id' => 36530])->assertOk();

    expect($this->dolibarr->calls[0]['data']['sqlfilters'])->toBe($filter);
})->with([
    'invoice' => ['invoice', "(t.elementtype:=:'invoice') and (t.fk_element:=:36530)"],
    'supplier invoice' => ['supplier_invoice', "(t.elementtype:=:'invoice_supplier') and (t.fk_element:=:36530)"],
    'order' => ['order', "(t.elementtype:=:'order') and (t.fk_element:=:36530)"],
    'supplier order' => ['supplier_order', "(t.elementtype:=:'order_supplier') and (t.fk_element:=:36530)"],
    'proposal' => ['proposal', "(t.elementtype:=:'propal') and (t.fk_element:=:36530)"],
    'product' => ['product', "(t.elementtype:=:'product') and (t.fk_element:=:36530)"],
    'contract' => ['contract', "(t.elementtype:=:'contract') and (t.fk_element:=:36530)"],
    'ticket' => ['ticket', "(t.elementtype:=:'ticket') and (t.fk_element:=:36530)"],
    'third party' => ['thirdparty', '(t.fk_soc:=:36530)'],
    'project' => ['project', '(t.fk_project:=:36530)'],
]);

it('adds the event code to the filter', function () {
    DolibarrServer::tool(GetEvents::class, ['object_type' => 'invoice', 'object_id' => 7, 'code' => 'AC_BILL_SENTBYMAIL'])->assertOk();

    expect($this->dolibarr->calls[0]['data']['sqlfilters'])
        ->toBe("(t.elementtype:=:'invoice') and (t.fk_element:=:7) and (t.code:=:'AC_BILL_SENTBYMAIL')");
});

it('restricts a caller allowed to read only their own events to the events they own', function () {
    $user = $this->mcpUser();
    $this->actAsMcpUser($user, ['agenda.myactions.read']);

    DolibarrServer::tool(GetEvents::class, ['code' => 'AC_BILL_VALIDATE'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['user_ids' => $user->dolibarr_id, 'sqlfilters' => "(t.code:=:'AC_BILL_VALIDATE')"]);
});

it('does not restrict a caller allowed to read every event', function () {
    DolibarrServer::tool(GetEvents::class)->assertOk();

    expect($this->dolibarr->calls[0]['data'])->not->toHaveKey('user_ids');
});

it('sorts by a given field, ascending unless told otherwise', function () {
    DolibarrServer::tool(GetEvents::class, ['sortfield' => 'code'])->assertOk();
    DolibarrServer::tool(GetEvents::class, ['sortorder' => 'ASC'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['sortfield' => 't.code', 'sortorder' => 'ASC'])
        ->and($this->dolibarr->calls[1]['data'])->toMatchArray(['sortfield' => 't.datep', 'sortorder' => 'ASC']);
});

it('refuses what would shape the filter or cannot be sorted, before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(GetEvents::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'type without id' => [['object_type' => 'invoice'], 'object_type and object_id must be given together.'],
    'id without type' => [['object_id' => 7], 'object_type and object_id must be given together.'],
    'unknown type' => [['object_type' => 'facture', 'object_id' => 7], 'The object_type argument must be one of: ' . implode(', ', ['contract', 'invoice', 'order', 'product', 'project', 'proposal', 'supplier_invoice', 'supplier_order', 'thirdparty', 'ticket']) . '.'],
    'id as text' => [['object_type' => 'invoice', 'object_id' => '7) or (1:=:1'], 'object id'],
    'code with a quote' => [['code' => "AC_X') or (t.id:>:0"], 'code'],
    'code with a space' => [['code' => 'AC BILL'], 'code'],
    'sort column' => [['sortfield' => 't.datep'], 'The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('event')->sortFields()) . '.'],
    'owner filter' => [['user_ids' => '1,2'], 'Unknown argument(s): user_ids.'],
]);

it('returns an empty page when nothing matches', function () {
    $this->dolibarr->respond('GET', 'agendaevents', []);

    DolibarrServer::tool(GetEvents::class, ['object_type' => 'ticket', 'object_id' => 1])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
});
