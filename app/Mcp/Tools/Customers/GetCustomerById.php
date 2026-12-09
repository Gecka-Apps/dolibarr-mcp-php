<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Customers;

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
 * Reads one third party.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_customer_by_id')]
#[Description('Get the details of exactly one customer/third party by numeric ID. Use this only when you already know the internal Dolibarr customer_id; to find one from a name, use search_customers or search_suppliers.')]
class GetCustomerById extends DolibarrTool
{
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
        return ['societe.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'customer_id' => $schema->integer()
                ->min(1)
                ->description('Exact numeric Dolibarr third party ID (not a name or a code).')
                ->required(),
            ...$this->detailParameters($schema, 'customer'),
        ];
    }

    /**
     * Fetch the third party. The endpoint has no "properties" parameter,
     * so the fields are kept here.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $customer = $context->client->get("thirdparties/{$request->integer('customer_id')}");
        $this->refuseUnknownFields($this->fields($request), [$customer]);

        return $this->json($this->shaper()->shape('customer:full', $customer, $this->fields($request)));
    }
}
