<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;
use App\Mcp\McpContext;
use App\Models\User;
use Illuminate\Support\Str;

// The invariants below run over every file of app/Dolibarr/Entities, so a
// new definition is checked without being named.

/**
 * Entity names of the definition files, from their class names.
 *
 * @return array<string, string>
 */
function definedEntities(): array
{
    $files = glob(dirname(__DIR__, 3) . '/app/Dolibarr/Entities/*.php') ?: [];
    sort($files, SORT_STRING);

    $names = array_map(fn(string $file): string => Str::snake(basename($file, '.php')), $files);

    return array_combine($names, $names);
}

it('finds each definition file under the name of its entity', function (string $entity) {
    $definition = EntityDefinition::of($entity);

    expect($definition)->toBeInstanceOf(EntityDefinition::class)
        ->and(Str::snake(class_basename($definition)))->toBe($entity)
        ->and(EntityDefinition::of(Str::upper($entity)))->toBeNull();
})->with(definedEntities());

it('has a consistent definition', function (string $entity) {
    $definition = EntityDefinition::of($entity);
    $kinds = [DolibarrDates::DATE, DolibarrDates::DATETIME];

    expect($definition->summary())->not->toBe([])->each->toBeString()
        ->and($definition->standard())->not->toBe([])->each->toBeString()
        ->and($definition->fields('summary'))->toBe($definition->summary())
        ->and($definition->fields('standard'))->toBe($definition->standard())
        ->and($definition->fields('full'))->toBeNull()
        ->and(array_unique($definition->dates()))->each->toBeIn($kinds)
        ->and(array_unique($definition->lineDates()))->each->toBeIn($kinds)
        ->and(array_intersect($definition->requestedOnly(), [...$definition->summary(), ...$definition->standard()]))->toBe([])
        ->and($definition->sortColumns())->each->toMatch('/^t\.[a-z_][a-z0-9_]*$/');

    if ($definition->sortColumns() !== []) {
        expect($definition->sortFields()[0])->toBe('id');
    }

    if ($definition->lineFields() === null) {
        expect($definition->lineDates())->toBe([]);
    } else {
        expect(array_diff(array_keys($definition->lineDates()), $definition->lineFields()))->toBe([]);
    }
})->with(definedEntities());

it('has no definition for an unknown entity or a name outside the convention', function (string $name) {
    expect(EntityDefinition::of($name))->toBeNull();
})->with(['warehouse', '', 'Invoice', 'invoice:full', '../invoice', 'entity_definition']);

it('builds the definition for the Dolibarr version being served', function () {
    $definition = new class (new DolibarrVersion()) extends EntityDefinition {
        public function summary(): array
        {
            return ['id', $this->version->pick(['14' => 'fk_statut', '22' => 'status'])];
        }

        public function standard(): array
        {
            return $this->summary();
        }
    };

    $user = new User(['dolibarr_id' => 1, 'login' => 'jdoe']);
    $identity = new DolibarrIdentity(1, 'jdoe', null, null, false, []);

    expect(app($definition::class)->summary())->toBe(['id', 'status']);

    foreach (['21.0.4' => 'fk_statut', '22.0.0' => 'status'] as $version => $field) {
        app()->instance(McpContext::class, new McpContext($user, $identity, Mockery::mock(DolibarrClient::class), new DolibarrVersion($version)));

        expect(app($definition::class)->summary())->toBe(['id', $field]);
    }
});
