<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Projects;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Finds the projects whose reference or title contains a text.
 *
 * The text reaches Dolibarr through containsPattern(), where a quote, a
 * parenthesis or a control character becomes the single-character
 * wildcard. For a text holding one, the projects Dolibarr returns are kept only when their reference
 * or title contains the text as typed, ignoring case and accents like the
 * database collation does.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('search_projects')]
#[Description('Search projects whose reference or title contains a text, ignoring case and accents. Use this when you have a partial or full project reference or title. Private projects you are not a contact of are left out.')]
class SearchProjects extends DolibarrTool
{
    use HidesPrivateProjects;

    /**
     * Default number of projects returned.
     */
    private const int DEFAULT_SEARCH_LIMIT = 20;

    /**
     * Characters containsPattern() turns into a wildcard.
     */
    private const string WIDENING = '/[\'"()\p{Cc}]/u';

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
        return ['projet.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()
                ->max(255)
                ->description('Text the project reference or title contains, taken literally.')
                ->required(),
            'limit' => $schema->integer()
                ->min(1)
                ->max(self::MAX_LIMIT)
                ->description(sprintf('Maximum number of projects to return, from 1 to %d (default: %d)', self::MAX_LIMIT, self::DEFAULT_SEARCH_LIMIT))
                ->default(self::DEFAULT_SEARCH_LIMIT),
            'fields' => $schema->string()
                ->description("Comma-separated list of fields to return (e.g. 'id,ref,title'). Default: standard set."),
        ];
    }

    /**
     * Ask Dolibarr for the projects matching the text, then keep those
     * visible to the caller.
     *
     * When the text holds a quote, a parenthesis or a control character,
     * which containsPattern() turns into a wildcard, Dolibarr matches more
     * than asked, so a full page is read and only the projects containing
     * the text as typed are kept.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $text = trim($request->string('query')->toString());
        $limit = $request->integer('limit', self::DEFAULT_SEARCH_LIMIT);
        $widened = preg_match(self::WIDENING, $text) === 1;
        $fields = $this->fields($request);

        $query = $this->withVisibilityProperties($context, [
            'limit' => $widened ? self::MAX_LIMIT : $limit,
            'sortfield' => 't.ref',
            'sortorder' => 'ASC',
            'sqlfilters' => "({$this->containsCriterion('t.ref', $text)} or {$this->containsCriterion('t.title', $text)})",
            'properties' => $this->shaper()->properties('project:standard', $fields),
        ], $widened ? ['ref', 'title'] : []);

        $projects = $context->client->list('projects', $query);

        if ($widened) {
            $projects = array_filter($projects, fn(mixed $project): bool => is_array($project) && $this->contains($project, $text));
        }

        $projects = $this->visibleProjects($context, $projects, $limit);
        $this->refuseUnknownFields($fields, $projects);

        return $this->json([
            'count' => count($projects),
            'items' => $this->shaper()->shape('project:standard', $projects, $fields),
        ]);
    }

    /**
     * Whether the reference or the title of a project contains the text,
     * ignoring case and accents.
     *
     * @param  array<mixed>  $project
     */
    private function contains(array $project, string $text): bool
    {
        $needle = $this->fold($text);

        foreach (['ref', 'title'] as $field) {
            if (is_string($project[$field] ?? null) && str_contains($this->fold($project[$field]), $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Text without case and accents.
     */
    private function fold(string $text): string
    {
        return Str::lower(Str::ascii($text));
    }
}
