<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools;

use App\Dolibarr\Contracts\ResponseShaper;
use App\Dolibarr\Contracts\SqlGateway;
use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\SqlUnavailableException;
use App\Enums\ToolCategory;
use App\Mcp\Attributes\RequiresDolibarr;
use App\Mcp\McpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchema as JsonSchemaFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\JsonSchema\ValidationRules;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use LogicException;

/**
 * A tool acting on Dolibarr on behalf of the authenticated user.
 *
 * A tool is listed and callable only when the MCP permissions of the user
 * cover its category, Dolibarr grants the user every right it requires,
 * the instance runs a version the RequiresDolibarr attribute of the tool
 * accepts and, for the database categories, the user may see every third
 * party and the SQL gateway is configured.
 *
 * Concrete tools live in one folder per domain under app/Mcp/Tools, where
 * the server finds them.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
abstract class DolibarrTool extends Tool
{
    /**
     * Default page size of list tools.
     */
    protected const DEFAULT_LIMIT = 20;

    /**
     * Largest page size of list tools. Dolibarr reads a limit of 0 as no
     * limit at all and loads every record one by one.
     */
    protected const MAX_LIMIT = 100;

    /**
     * Largest page number of list tools. Dolibarr multiplies the page by
     * the limit, and an overflowing product brings back the first page or
     * an SQL error, depending on the values.
     */
    protected const MAX_PAGE = 1_000_000;

    /**
     * Dolibarr right to see the third parties of every sales representative.
     */
    protected const ALL_THIRD_PARTIES_RIGHT = 'societe.client.voir';

    /**
     * Access class matched against the MCP permissions of the user.
     */
    abstract public function category(): ToolCategory;

    /**
     * Dolibarr rights the user must hold, as dotted paths. A right that
     * differs between versions comes from $this->version()->pick().
     *
     * @return list<string>
     */
    abstract public function requiredRights(): array;

    /**
     * Run the tool with validated arguments.
     *
     * @throws DolibarrApiException
     * @throws SqlUnavailableException
     * @throws ValidationException
     */
    abstract protected function run(Request $request, McpContext $context): Response;

    /**
     * Whether the tool is listed for the current request.
     */
    public function shouldRegister(): bool
    {
        $context = McpContext::current();

        return $context !== null && $this->authorizedFor($context);
    }

    /**
     * Whether the caller of a request may see and run the tool.
     *
     * The database categories also require the right to see every third
     * party: the REST API narrows a user without it to the third parties
     * they are sales representative of, which raw SQL cannot do.
     */
    public function authorizedFor(McpContext $context): bool
    {
        if (! $context->user->allows($this->category())) {
            return false;
        }

        if (! $context->identity->hasRights($this->requiredRights())) {
            return false;
        }

        if (! $this->supports($context->version)) {
            return false;
        }

        return match ($this->category()) {
            ToolCategory::Sql, ToolCategory::Accounting => $context->identity->hasRight(self::ALL_THIRD_PARTIES_RIGHT)
                && app(SqlGateway::class)->configured(),
            default => true,
        };
    }

    /**
     * Whether the tool works with this Dolibarr version, per its
     * RequiresDolibarr attribute. A tool without one works with any.
     */
    public function supports(DolibarrVersion $version): bool
    {
        $requires = $this->resolveAttribute(RequiresDolibarr::class);

        return ! $requires instanceof RequiresDolibarr || $version->within($requires->min, $requires->max);
    }

    /**
     * Check access again, validate the arguments against the input schema
     * and run the tool, turning Dolibarr failures into error results.
     *
     * An argument the schema does not declare is refused rather than
     * dropped: a misspelt filter would otherwise return unfiltered data.
     *
     * @throws ValidationException
     */
    public function handle(Request $request): Response
    {
        $context = McpContext::current();

        if ($context === null || ! $this->authorizedFor($context)) {
            return Response::error("The tool [{$this->name()}] is not available to the current user.");
        }

        $schema = JsonSchemaFactory::object($this->schema(...))->toArray();
        $accepted = array_keys($schema['properties'] ?? []);
        $unknown = array_diff(array_keys($request->all()), $accepted);

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'arguments' => 'Unknown argument(s): ' . implode(', ', $unknown) . '. Accepted: ' . implode(', ', $accepted) . '.',
            ]);
        }

        $arguments = $request->validate(ValidationRules::for($schema), $this->enumMessages($schema));

        try {
            return $this->run(new Request($arguments, $request->meta()), $context);
        } catch (DolibarrApiException $e) {
            return Response::error(match (true) {
                $e->status === 0 => "Dolibarr could not be reached: {$e->getMessage()}",
                $e->status >= 400 => "Dolibarr refused the request (HTTP {$e->status}): {$e->getMessage()}",
                default => "Unexpected answer from Dolibarr (HTTP {$e->status}): {$e->getMessage()}",
            });
        } catch (SqlUnavailableException $e) {
            return Response::error("The Dolibarr database is not available: {$e->getMessage()}");
        }
    }

    /**
     * Tool hints derived from the category.
     *
     * @return array<string, mixed>
     */
    public function annotations(): array
    {
        return match ($this->category()) {
            ToolCategory::Write, ToolCategory::Delete => [
                'readOnlyHint' => false,
                'destructiveHint' => true,
                'idempotentHint' => false,
                'openWorldHint' => false,
            ],
            ToolCategory::Read, ToolCategory::Sql, ToolCategory::Accounting => [
                'readOnlyHint' => true,
                'openWorldHint' => false,
            ],
        };
    }

    /**
     * Tool definition, refusing arguments the schema does not declare.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $definition = parent::toArray();
        $definition['inputSchema']['additionalProperties'] = false;

        return $definition;
    }

    /**
     * Validation messages listing the accepted values of each argument
     * restricted to an enumeration.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, string>
     */
    protected function enumMessages(array $schema): array
    {
        $messages = [];

        foreach ($schema['properties'] ?? [] as $name => $property) {
            if (isset($property['enum'])) {
                $messages["{$name}.in"] = "The {$name} argument must be one of: " . implode(', ', $property['enum']) . '.';
            }
        }

        return $messages;
    }

    /**
     * Paging, field selection and sort parameters shared by list tools.
     *
     * @param  string  $entity  Name of the entity definition of the listed records
     * @param  string  $items  Plural noun of the records in descriptions
     * @return array<string, Type>
     */
    protected function listParameters(JsonSchema $schema, string $entity, string $items): array
    {
        return [
            'limit' => $schema->integer()
                ->min(1)
                ->max(self::MAX_LIMIT)
                ->description(sprintf('Maximum number of %s to return, from 1 to %d (default: %d)', $items, self::MAX_LIMIT, self::DEFAULT_LIMIT))
                ->default(self::DEFAULT_LIMIT),
            'page' => $schema->integer()
                ->min(1)
                ->max(self::MAX_PAGE)
                ->description('Page number, from 1 (default: 1)')
                ->default(1),
            'fields' => $schema->string()
                ->description("Comma-separated list of fields to return (e.g. 'id,ref,total_ttc'). Default: optimized summary set."),
            'sortfield' => $schema->string()
                ->enum($this->entity($entity)->sortFields())
                ->description('Output field to sort by (default: id)'),
            'sortorder' => $schema->string()
                ->enum(['ASC', 'DESC'])
                ->description('Sort direction (default: ASC)'),
        ];
    }

    /**
     * Field selection parameter shared by detail tools, naming the fields
     * of the entity returned only on request.
     *
     * @return array<string, Type>
     */
    protected function detailParameters(JsonSchema $schema, string $entity): array
    {
        $hidden = $this->entity($entity)->requestedOnly();

        return [
            'fields' => $schema->string()
                ->description($hidden === []
                    ? 'Comma-separated fields to return. Default: every field.'
                    : 'Comma-separated fields to return. Default: every field except ' . implode(', ', $hidden) . ', returned only when named here.'),
        ];
    }

    /**
     * Quoted "sqlfilters" LIKE value matching any text that contains the
     * term, taken literally.
     *
     * The LIKE wildcards are escaped. Quotes and parentheses, which
     * delimit criteria in "sqlfilters", become the single-character
     * wildcard, so text from the caller never shapes the filter. So do
     * double quotes and control characters, which Dolibarr refuses in any
     * request value.
     */
    protected function containsPattern(string $term): string
    {
        $escaped = strtr($term, [
            '\\' => '\\\\',
            '%' => '\\%',
            '_' => '\\_',
            "'" => '_',
            '"' => '_',
            '(' => '_',
            ')' => '_',
        ]);

        $escaped = (string) preg_replace('/\p{Cc}/u', '_', $escaped);

        return "'%{$escaped}%'";
    }

    /**
     * "sqlfilters" criterion matching a column that contains the text.
     */
    protected function containsCriterion(string $column, string $text): string
    {
        return $this->likeCriterion($column, $this->containsPattern($text));
    }

    /**
     * "sqlfilters" criterion matching a column that starts with the text.
     */
    protected function startsWithCriterion(string $column, string $text): string
    {
        return $this->likeCriterion($column, "'{$this->literal($text)}%'");
    }

    /**
     * "sqlfilters" criterion matching a column equal to the text, under the
     * collation of the column.
     */
    protected function equalsCriterion(string $column, string $text): string
    {
        return $this->likeCriterion($column, "'{$this->literal($text)}'");
    }

    /**
     * "sqlfilters" criterion on the third party column.
     *
     * Up to Dolibarr 24.0.3, the thirdparty_ids parameter of the document lists
     * lifts the restriction of a user who sees only the third parties they
     * are sales representative of, while this criterion stays bounded by it.
     */
    protected function thirdPartyCriterion(int $thirdPartyId): string
    {
        return sprintf('(t.fk_soc:=:%d)', $thirdPartyId);
    }

    /**
     * "sqlfilters" criterion on the status column, for a status filter
     * validated against the codes of the entity.
     *
     * @param  array<string, int>  $codes  Status code of each value of the filter
     */
    protected function statusCriterion(array $codes, string $status): string
    {
        return sprintf('(t.fk_statut:=:%d)', $codes[$status]);
    }

    /**
     * A list query with its "sqlfilters" criteria, all of which must hold.
     *
     * @param  array<string, scalar|null>  $query
     * @param  list<string>  $criteria  Built by the criterion methods only
     * @return array<string, scalar|null>
     */
    protected function withCriteria(array $query, array $criteria): array
    {
        if (isset($query['sqlfilters']) && $query['sqlfilters'] !== '') {
            array_unshift($criteria, (string) $query['sqlfilters']);
        }

        if ($criteria !== []) {
            $query['sqlfilters'] = implode(' and ', $criteria);
        }

        return $query;
    }

    /**
     * Paging and sort of the request, the standard properties of the entity
     * or the requested fields, and the criterion: the query of a search
     * tool, which returns the standard tier.
     *
     * @param  string  $criterion  Built by the criterion methods only
     * @return array<string, scalar|null>
     */
    protected function searchQuery(Request $request, string $entity, string $criterion): array
    {
        $query = $this->listQuery($request, $entity);
        $query['properties'] = $this->shaper()->properties("{$entity}:standard", $this->fields($request));
        $query['sqlfilters'] = $criterion;

        return $query;
    }

    /**
     * Refuse a third party the user may not see.
     *
     * Reading the third party applies the restriction of a user who sees
     * only the third parties they are sales representative of. A creation
     * endpoint that does not check it is preceded by that read; one that
     * does from some version names it, and from there nothing is read.
     *
     * @param  string|null  $checkedFrom  First version whose endpoint checks it, null when none does
     *
     * @throws ValidationException
     * @throws DolibarrApiException on a failure other than a refusal
     */
    protected function requireVisibleThirdParty(McpContext $context, int $thirdPartyId, ?string $checkedFrom = null): void
    {
        if ($context->identity->hasRight(self::ALL_THIRD_PARTIES_RIGHT)) {
            return;
        }

        if ($checkedFrom !== null && $context->version->atLeast($checkedFrom)) {
            return;
        }

        try {
            $context->client->get("thirdparties/{$thirdPartyId}");
        } catch (DolibarrApiException $e) {
            if (! in_array($e->status, [401, 403, 404], true)) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'third_party' => "Third party {$thirdPartyId} does not exist or is not visible to you.",
            ]);
        }
    }

    /**
     * Refusal of an update that changes nothing, naming the arguments that
     * would: every argument of the tool but the identifiers given.
     */
    protected function nothingToChange(string ...$identifiers): ValidationException
    {
        $arguments = array_diff(array_keys(JsonSchemaFactory::object($this->schema(...))->toArray()['properties'] ?? []), $identifiers);

        return ValidationException::withMessages([
            'arguments' => 'Nothing to change: give at least one of ' . implode(', ', $arguments) . '.',
        ]);
    }

    /**
     * Identifier of a created object: Dolibarr answers with the bare id, as
     * a number or a string of digits, or with an object carrying it.
     */
    protected function createdId(mixed $result): mixed
    {
        if (is_array($result)) {
            return $result['id'] ?? $result['success']['id'] ?? $result;
        }

        return is_numeric($result) ? (int) $result : $result;
    }

    /**
     * Delete an object, then check it is gone.
     *
     * Several delete endpoints answer success although nothing was deleted:
     * they take an error code for success, or the database rolls back a
     * deletion whose failure they do not check.
     *
     * @param  string  $label  The object, as the error names it ("Order 12")
     *
     * @throws ValidationException when the object still exists
     * @throws DolibarrApiException
     */
    protected function deleteAndConfirm(McpContext $context, string $path, string $label): void
    {
        $context->client->delete($path);

        try {
            $context->client->get($path);
        } catch (DolibarrApiException $e) {
            if ($e->status === 404) {
                return;
            }

            throw $e;
        }

        throw ValidationException::withMessages([
            'deletion' => "Dolibarr answered that {$label} was deleted, but it still exists: nothing was deleted.",
        ]);
    }

    /**
     * The text escaped for a LIKE value, without the wildcards around it.
     */
    private function literal(string $text): string
    {
        return substr($this->containsPattern($text), 2, -2);
    }

    /**
     * One LIKE criterion on a column of the main table of the endpoint.
     *
     * @throws InvalidArgumentException for anything but a "t." column
     */
    private function likeCriterion(string $column, string $pattern): string
    {
        if (preg_match('/^t\.[a-z_][a-z0-9_]*$/', $column) !== 1) {
            throw new InvalidArgumentException("Not a column of the main table: {$column}.");
        }

        return "({$column}:like:{$pattern})";
    }

    /**
     * Fields requested through the "fields" argument, or null for the
     * default set.
     *
     * @return list<string>|null
     */
    protected function fields(Request $request): ?array
    {
        $fields = $request->string('fields')
            ->explode(',')
            ->map(fn(string $field): string => trim($field))
            ->filter()
            ->values()
            ->all();

        return $fields === [] ? null : $fields;
    }

    /**
     * Refuse the requested fields that none of the objects carries.
     *
     * Dolibarr returns every property an object has, an empty one as null,
     * and leaves out a requested property the object does not have, so a
     * field missing from every object does not exist. An answer without
     * objects proves nothing and is accepted.
     *
     * @param  list<string>|null  $fields
     * @param  array<mixed>  $objects  Objects as Dolibarr returns them
     *
     * @throws ValidationException
     */
    protected function refuseUnknownFields(?array $fields, array $objects): void
    {
        $objects = array_filter($objects, is_array(...));

        if ($fields === null || $objects === []) {
            return;
        }

        $present = array_merge(...array_map(array_keys(...), array_values($objects)));
        $unknown = array_values(array_unique(array_diff($fields, $present)));

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'fields' => 'Unknown field(s): ' . implode(', ', $unknown) . '.',
            ]);
        }
    }

    /**
     * Query of a Dolibarr list endpoint: limit, page, sort column and the
     * properties selector of the entity.
     *
     * Tool pages count from 1, Dolibarr pages from 0. The sort field has
     * been validated against the sortable fields of the entity, so it
     * always maps to a column.
     *
     * @return array<string, scalar|null>
     */
    protected function listQuery(Request $request, string $entity): array
    {
        $query = ['limit' => $request->integer('limit', self::DEFAULT_LIMIT)];

        $page = $request->integer('page', 1);

        if ($page > 1) {
            $query['page'] = $page - 1;
        }

        $query['sortfield'] = $this->entity($entity)->sortColumns()[$request->string('sortfield', 'id')->toString()] ?? null;
        $query['sortorder'] = $request->string('sortorder', 'ASC')->toString();

        $properties = $this->shaper()->properties($entity, $this->fields($request));

        if ($properties !== null) {
            $query['properties'] = $properties;
        }

        return $query;
    }

    /**
     * Shaped page of a list endpoint, wrapped with its count and page.
     *
     * @param  array<mixed>  $items
     *
     * @throws ValidationException
     */
    protected function listResponse(Request $request, string $entity, array $items): Response
    {
        $items = array_values($items);
        $this->refuseUnknownFields($this->fields($request), $items);
        $shaped = $this->shaper()->shape($entity, $items, $this->fields($request));

        return $this->json([
            'count' => count($items),
            'page' => $request->integer('page', 1),
            'items' => $shaped,
        ]);
    }

    /**
     * Compact JSON text result.
     */
    protected function json(mixed $data): Response
    {
        return Response::text(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Response shaper of the application.
     */
    protected function shaper(): ResponseShaper
    {
        return app(ResponseShaper::class);
    }

    /**
     * Definition of an entity the tool works on.
     *
     * @throws LogicException when the entity has no definition
     */
    protected function entity(string $name): EntityDefinition
    {
        return EntityDefinition::of($name) ?? throw new LogicException("No definition for the Dolibarr entity [{$name}].");
    }

    /**
     * Version of the Dolibarr instance of the request being served.
     */
    protected function version(): DolibarrVersion
    {
        return app(DolibarrVersion::class);
    }
}
