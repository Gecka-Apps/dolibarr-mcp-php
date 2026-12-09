<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Enums\ToolCategory;
use App\Mcp\Attributes\RequiresDolibarr;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\DolibarrTool;
use App\Models\User;
use Laravel\Mcp\Server\Attributes\Instructions;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

// Every test here runs over the tools the server discovers, so a new tool
// is held to the same rules without being named.

/**
 * MCP permissions covering a category.
 *
 * @return array<string, bool>
 */
function permissionsCovering(ToolCategory $category): array
{
    return match ($category) {
        ToolCategory::Read => [],
        ToolCategory::Write => ['can_write' => true],
        ToolCategory::Delete => ['can_delete' => true],
        ToolCategory::Sql => ['can_sql' => true],
        ToolCategory::Accounting => ['can_accounting' => true],
    };
}

/**
 * Supported version bounds of a tool class, null when it has none.
 */
function versionBoundsOf(string $class): ?RequiresDolibarr
{
    $attributes = (new ReflectionClass($class))->getAttributes(RequiresDolibarr::class);

    return $attributes === [] ? null : $attributes[0]->newInstance();
}

/**
 * Version just past a bound, below it or above it, in the components the
 * bound gives: 20.0 gives 19.0 below and 20.1 above.
 */
function versionBeside(string $bound, int $step): DolibarrVersion
{
    $parts = array_map(intval(...), explode('.', $bound));
    $last = count($parts) - 1;

    if ($step < 0) {
        while ($last > 0 && $parts[$last] === 0) {
            $last--;
        }
    }

    $parts[$last] += $step;

    return new DolibarrVersion(implode('.', $parts));
}

it('lists a tool with its permission, its rights and a supported version, and not without one of them', function (string $class) {
    $this->fakeDolibarr();

    /** @var DolibarrTool $tool */
    $tool = app($class);
    $permissions = permissionsCovering($tool->category());
    $bounds = versionBoundsOf($class);
    $version = new DolibarrVersion($bounds?->min ?? $bounds?->max);
    $user = $this->mcpUser($permissions);

    $this->actAsMcpUser($user, [], $version);
    $rights = $tool->requiredRights();
    $database = in_array($tool->category(), [ToolCategory::Sql, ToolCategory::Accounting], true);

    if ($database) {
        $rights[] = 'societe.client.voir';
    }

    $listed = function (User|array $who, array $rights, ?DolibarrVersion $at = null) use ($tool, $version): bool {
        $this->actAsMcpUser($who instanceof User ? $who : $this->mcpUser($who), $rights, $at ?? $version);

        return in_array($tool->name(), DolibarrServer::tools()->names(), true);
    };

    expect($listed($user, $rights))->toBeTrue();

    foreach ($rights as $right) {
        expect($listed($user, array_values(array_diff($rights, [$right]))))->toBeFalse("Listed without {$right}.");
    }

    expect($listed(['can_use' => false, ...$permissions], $rights))->toBeFalse('Listed without the use permission.');

    if ($permissions !== []) {
        expect($listed([], $rights))->toBeFalse('Listed without the permission of its category.');

        $others = ['can_write' => true, 'can_delete' => true, 'can_sql' => true, 'can_accounting' => true];
        expect($listed(array_diff_key($others, $permissions), $rights))->toBeFalse('Listed with every permission but that of its category.');
    }

    if ($bounds?->min !== null) {
        expect($listed($user, $rights, versionBeside($bounds->min, -1)))->toBeFalse('Listed below its minimum version.');
    }

    if ($bounds?->max !== null) {
        expect($listed($user, $rights, versionBeside($bounds->max, 1)))->toBeFalse('Listed above its maximum version.');
    }

    if ($database) {
        $this->sql->configured = false;
        expect($listed($user, $rights))->toBeFalse('Listed without a configured SQL gateway.');
    }
})->with(fn(): array => DolibarrServer::toolClasses());

it('publishes a closed input schema and the annotations of the category', function (string $class) {
    $this->fakeDolibarr();

    /** @var DolibarrTool $tool */
    $tool = app($class);
    $bounds = versionBoundsOf($class);
    $version = new DolibarrVersion($bounds?->min ?? $bounds?->max);
    $user = $this->mcpUser(['can_write' => true, 'can_delete' => true, 'can_sql' => true, 'can_accounting' => true]);

    $this->actAsMcpUser($user, [], $version);
    $this->actAsMcpUser($user, [...$tool->requiredRights(), 'societe.client.voir'], $version);

    $definition = DolibarrServer::tools()->definition($tool->name());

    expect($definition['inputSchema']['additionalProperties'])->toBeFalse()
        ->and($definition['annotations'])->toMatchArray(match ($tool->category()) {
            ToolCategory::Write, ToolCategory::Delete => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false],
            ToolCategory::Read, ToolCategory::Sql, ToolCategory::Accounting => ['readOnlyHint' => true, 'openWorldHint' => false],
        });
})->with(fn(): array => DolibarrServer::toolClasses());

it('does not treat the Dolibarr admin flag as a business right', function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true, 'can_delete' => true, 'can_sql' => true, 'can_accounting' => true]), [], admin: true);

    $listed = DolibarrServer::tools()->names();
    $withoutRights = collect(DolibarrServer::toolClasses())
        ->map(fn(string $class): DolibarrTool => app($class))
        ->filter(fn(DolibarrTool $tool): bool => $tool->requiredRights() === [])
        ->map(fn(DolibarrTool $tool): string => $tool->name());

    expect(array_diff($listed, $withoutRights->all()))->toBe([]);
});

it('lists nothing outside an authenticated request', function () {
    $this->fakeDolibarr();

    expect(DolibarrServer::tools()->names())->toBe([]);
});

it('mentions no tool the server does not offer', function () {
    $this->fakeDolibarr();
    $user = $this->mcpUser(['can_write' => true, 'can_delete' => true, 'can_sql' => true, 'can_accounting' => true]);

    $this->actAsMcpUser($user, [], new DolibarrVersion());
    $rights = collect(DolibarrServer::toolClasses())
        ->flatMap(fn(string $class): array => app($class)->requiredRights())
        ->push('societe.client.voir')
        ->unique()
        ->values()
        ->all();
    $this->actAsMcpUser($user, $rights, new DolibarrVersion());

    $tools = DolibarrServer::tools();
    $instructions = (new ReflectionClass(DolibarrServer::class))->getAttributes(Instructions::class)[0]->newInstance()->value;

    preg_match_all('/\b(?:get|search|create|update|delete|list|set|add|remove|validate|resolve|link|unlink|sign|convert|build|test)_[a-z_]+\b/', $tools->text() . ' ' . $instructions, $matches);

    expect($tools->names())->not->toBe([])
        ->and(array_values(array_diff(array_unique($matches[0]), $tools->names())))->toBe([]);
});
