<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Customers;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Creates a third party, as customer, supplier or both.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('create_customer')]
#[Description('Create a new customer/third party')]
class CreateCustomer extends DolibarrTool
{
    /**
     * Arguments sent to Dolibarr under their own name.
     */
    private const PASSTHROUGH = ['name', 'email', 'phone', 'address', 'town', 'zip', 'name_alias', 'idprof1', 'tva_intra', 'country_id', 'status'];

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Write;
    }

    /**
     * {@inheritDoc}
     */
    public function requiredRights(): array
    {
        return ['societe.creer'];
    }

    /**
     * {@inheritDoc}
     *
     * Lengths are those of the llx_societe columns: Dolibarr answers a
     * longer value with an internal error. It stores an email address
     * without checking it.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->max(128)->description('Customer name')->required(),
            'email' => $schema->string()->max(128)->format('email')->description('Email address'),
            'phone' => $schema->string()->max(30)->description('Phone number'),
            'address' => $schema->string()->max(255)->description('Customer address'),
            'town' => $schema->string()->max(50)->description('City/Town'),
            'zip' => $schema->string()->max(25)->description('Postal code'),
            'name_alias' => $schema->string()->max(128)->description('Alias / commercial name'),
            'idprof1' => $schema->string()->max(128)->description('Business registration number (RIDET in New Caledonia)'),
            'tva_intra' => $schema->string()->max(20)->description('VAT / tax intra number'),
            'country_id' => $schema->integer()->min(1)->description('Dolibarr country ID'),
            'type' => $schema->integer()->enum([1, 2, 3])->description('Customer type (1=Customer, 2=Supplier, 3=Both)')->default(1),
            'status' => $schema->integer()->enum([0, 1])->description('Status (1=Active, 0=Inactive)')->default(1),
        ];
    }

    /**
     * Build the third party payload and return the identifier Dolibarr
     * assigns.
     *
     * A "-1" customer or supplier code asks Dolibarr to generate it with
     * its numbering module, which the API requires under mask-based
     * numbering.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $payload = $request->all(self::PASSTHROUGH);

        if ($request->has('type')) {
            $type = $request->integer('type');
            $payload['client'] = in_array($type, [1, 3], true) ? 1 : 0;
            $payload['fournisseur'] = in_array($type, [2, 3], true) ? 1 : 0;
        } else {
            $payload['client'] = 1;
        }

        if ($payload['client'] === 1) {
            $payload['code_client'] = '-1';
        }

        if (($payload['fournisseur'] ?? 0) === 1) {
            $payload['code_fournisseur'] = '-1';
        }

        $payload += ['status' => 1];

        $result = $context->client->post('thirdparties', $payload);

        return $this->json(['id' => $this->createdId($result)]);
    }
}
