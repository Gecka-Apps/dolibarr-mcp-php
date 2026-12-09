<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Customers;

use App\Dolibarr\Exceptions\DolibarrApiException;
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
 * Changes the given fields of a third party, leaving the others as they
 * are.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('update_customer')]
#[Description('Update an existing customer/third party: only the fields given are changed. Returns the third party as stored afterwards.')]
class UpdateCustomer extends DolibarrTool
{
    /**
     * Arguments sent to Dolibarr under their own name.
     */
    private const PASSTHROUGH = [
        'name', 'email', 'phone', 'address', 'town', 'zip', 'name_alias', 'idprof1',
        'tva_intra', 'country_id', 'status', 'client', 'fournisseur',
    ];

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
     * Lengths are those of the llx_societe columns.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'customer_id' => $schema->integer()->min(1)->description('Numeric Dolibarr ID of the third party to update')->required(),
            'name' => $schema->string()->max(128)->description('Name'),
            'email' => $schema->string()->max(128)->format('email')->description('Email address'),
            'phone' => $schema->string()->max(30)->description('Phone number'),
            'address' => $schema->string()->max(255)->description('Address'),
            'town' => $schema->string()->max(50)->description('City/Town'),
            'zip' => $schema->string()->max(25)->description('Postal code'),
            'name_alias' => $schema->string()->max(128)->description('Alias / commercial name'),
            'idprof1' => $schema->string()->max(128)->description('Business registration number (RIDET in New Caledonia)'),
            'tva_intra' => $schema->string()->max(20)->description('VAT / tax intra number'),
            'country_id' => $schema->integer()->min(1)->description('Dolibarr country ID'),
            'status' => $schema->integer()->enum([0, 1])->description('Status (1=Active, 0=Closed)'),
            'client' => $schema->integer()->enum([0, 1, 2, 3])->description('Customer flag: 0=neither customer nor prospect, 1=customer, 2=prospect, 3=customer and prospect. Leaves the supplier flag as it is.'),
            'fournisseur' => $schema->integer()->enum([0, 1])->description('Supplier flag: 1=supplier, 0=not a supplier. Leaves the customer flag as it is.'),
        ];
    }

    /**
     * Send the given fields and return the third party Dolibarr answers
     * with.
     *
     * A third party becoming a customer, prospect or supplier without the
     * matching code gets "-1", which asks Dolibarr to generate it, as the
     * numbering modules with a mask require.
     *
     * @throws DolibarrApiException
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $payload = $request->all(self::PASSTHROUGH);

        if ($payload === []) {
            throw $this->nothingToChange('customer_id');
        }

        if (isset($payload['name']) && trim($payload['name']) === '') {
            throw ValidationException::withMessages(['name' => 'The name cannot be blank.']);
        }

        $id = $request->integer('customer_id');
        $becomesCustomer = ($payload['client'] ?? 0) !== 0;
        $becomesSupplier = ($payload['fournisseur'] ?? 0) === 1;

        if ($becomesCustomer || $becomesSupplier) {
            $current = $context->client->get("thirdparties/{$id}");
            $current = is_array($current) ? $current : [];

            if ($becomesCustomer && $this->blank($current['code_client'] ?? null)) {
                $payload['code_client'] = '-1';
            }

            if ($becomesSupplier && $this->blank($current['code_fournisseur'] ?? null)) {
                $payload['code_fournisseur'] = '-1';
            }
        }

        $customer = $context->client->put("thirdparties/{$id}", $payload);

        return $this->json($this->shaper()->shape('customer:standard', $customer));
    }

    /**
     * Whether a code read from Dolibarr is missing.
     */
    private function blank(mixed $code): bool
    {
        return $code === null || trim((string) $code) === '';
    }
}
