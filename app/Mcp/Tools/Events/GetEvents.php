<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Events;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Pages through the agenda events, most recent first, optionally those of
 * one record or of one event code.
 *
 * Dolibarr up to 24.0.1 lists the events of every user to someone allowed to
 * read only their own, so a caller without the right to read all events
 * gets the events they own and nothing else.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_events')]
#[Description('List agenda events, most recent first. Pass object_type and object_id to get the history of one record (e.g. an invoice: validation, emails sent, payments), as shown in its Events tab in Dolibarr. Automatic events exist only for the actions the Agenda module is set up to log. Emails sent from Dolibarr are events too: email_to and email_subject are returned, and fields can add email_from, email_tocc, email_tobcc and note_private (the body of the email). A user who may read only their own events gets only the events they own.')]
class GetEvents extends DolibarrTool
{
    /**
     * Dolibarr right to read the events of every user.
     */
    private const string ALL_EVENTS_RIGHT = 'agenda.allactions.read';

    /**
     * Criterion selecting the events of one record, per object type, the
     * record ID standing for %d.
     *
     * @var array<string, string>
     */
    private const array OBJECT_FILTERS = [
        'contract' => "(t.elementtype:=:'contract') and (t.fk_element:=:%d)",
        'invoice' => "(t.elementtype:=:'invoice') and (t.fk_element:=:%d)",
        'order' => "(t.elementtype:=:'order') and (t.fk_element:=:%d)",
        'product' => "(t.elementtype:=:'product') and (t.fk_element:=:%d)",
        'project' => '(t.fk_project:=:%d)',
        'proposal' => "(t.elementtype:=:'propal') and (t.fk_element:=:%d)",
        'supplier_invoice' => "(t.elementtype:=:'invoice_supplier') and (t.fk_element:=:%d)",
        'supplier_order' => "(t.elementtype:=:'order_supplier') and (t.fk_element:=:%d)",
        'thirdparty' => '(t.fk_soc:=:%d)',
        'ticket' => "(t.elementtype:=:'ticket') and (t.fk_element:=:%d)",
    ];

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Read;
    }

    /**
     * {@inheritDoc}
     */
    public function requiredRights(): array
    {
        return ['agenda.myactions.read'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        $parameters = $this->listParameters($schema, 'event', 'events');
        $parameters['sortfield']->description('Output field to sort by (default: datep, the start date)');
        $parameters['sortorder']->description('Sort direction (default: DESC without sortfield, ASC with it)');

        return [
            'object_type' => $schema->string()
                ->enum(array_keys(self::OBJECT_FILTERS))
                ->description('Kind of record the events are attached to; thirdparty covers customers and suppliers. Requires object_id.'),
            'object_id' => $schema->integer()
                ->min(1)
                ->description('Numeric Dolibarr ID of that record. Requires object_type.'),
            'code' => $schema->string()
                ->max(50)
                ->pattern('^[A-Za-z0-9_]+$')
                ->description('Exact event code to keep, e.g. AC_BILL_SENTBYMAIL or AC_PROPAL_SENTBYMAIL for emails sent, AC_BILL_VALIDATE, AC_BILL_PAYED.'),
            ...$parameters,
        ];
    }

    /**
     * Build the filter from the validated record and code, and restrict a
     * caller without the right to read every event to their own.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        if ($request->filled('object_type') !== $request->filled('object_id')) {
            throw ValidationException::withMessages([
                'object_type' => 'object_type and object_id must be given together.',
            ]);
        }

        $filters = [];

        if ($request->filled('object_type')) {
            $filters[] = sprintf(self::OBJECT_FILTERS[$request->string('object_type')->toString()], $request->integer('object_id'));
        }

        if ($request->filled('code')) {
            $filters[] = "(t.code:=:'{$request->string('code')}')";
        }

        $query = $this->withCriteria($this->listQuery($request, 'event'), $filters);

        if (! $request->filled('sortfield')) {
            $query['sortfield'] = 't.datep';
            $query['sortorder'] = $request->string('sortorder', 'DESC')->toString();
        }

        if (! $context->identity->hasRight(self::ALL_EVENTS_RIGHT)) {
            $query['user_ids'] = $context->identity->id;
        }

        return $this->listResponse($request, 'event', $context->client->list('agendaevents', $query));
    }
}
