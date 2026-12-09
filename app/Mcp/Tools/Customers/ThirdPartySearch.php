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

/**
 * Searches the third parties of one kind whose name or alias contains a
 * term, returning them in the standard shape.
 *
 * The term reaches Dolibarr inside a "sqlfilters" LIKE value, where
 * parentheses are structural and a quote cannot be written: both become
 * the single-character wildcard. The wildcards % and _ and the backslash
 * are escaped with a backslash, which survives the escaping Dolibarr
 * applies, so they match themselves.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
abstract class ThirdPartySearch extends DolibarrTool
{
    /**
     * Longest term accepted, the length of the name column.
     */
    protected const QUERY_LENGTH = 128;

    /**
     * "sqlfilters" criterion selecting the kind of third party searched.
     */
    abstract protected function kind(): string;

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
            'query' => $schema->string()
                ->max(self::QUERY_LENGTH)
                ->description('Text the name or the alias contains, ignoring case. Matched literally, except that an apostrophe or a parenthesis matches any single character.')
                ->required(),
            ...$this->listParameters($schema, 'customer', 'third parties'),
            'fields' => $schema->string()
                ->description("Comma-separated list of fields to return (e.g. 'id,name,code_client'). Default: standard set."),
        ];
    }

    /**
     * Search the third parties of the kind of the tool.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $text = trim($request->string('query')->toString());
        $criterion = "{$this->kind()} and ({$this->containsCriterion('t.nom', $text)} or {$this->containsCriterion('t.name_alias', $text)})";

        return $this->listResponse($request, 'customer:standard', $context->client->list('thirdparties', $this->searchQuery($request, 'customer', $criterion)));
    }
}
