<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\Contracts\SqlGateway;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Data\DolibarrVersion;
use App\Enums\ToolCategory;
use App\Mcp\Attributes\RequiresDolibarr;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Tool of the given category requiring the given rights.
 *
 * @param  list<string>  $rights
 */
function fakeToolOf(ToolCategory $category, array $rights): DolibarrTool
{
    return new class ($category, $rights) extends DolibarrTool {
        public function __construct(private ToolCategory $kind, private array $rights) {}

        public function category(): ToolCategory
        {
            return $this->kind;
        }

        public function requiredRights(): array
        {
            return $this->rights;
        }

        protected function run(Request $request, McpContext $context): Response
        {
            return Response::text('ran');
        }
    };
}

/**
 * Context of a user with the given permissions and Dolibarr rights.
 *
 * @param  array<string, bool>  $permissions
 * @param  list<string>  $rights
 */
function mcpContextOf(array $permissions, array $rights, ?string $version = null): McpContext
{
    $user = new User([
        'dolibarr_id' => 1,
        'login' => 'jdoe',
        'can_use' => true,
        'can_write' => false,
        'can_delete' => false,
        'can_sql' => false,
        'can_accounting' => false,
        ...$permissions,
    ]);

    return new McpContext($user, new DolibarrIdentity(1, 'jdoe', null, null, false, $rights), Mockery::mock(DolibarrClient::class), new DolibarrVersion($version));
}

it('requires the accounting permission, the right and a configured gateway for accounting tools', function (array $permissions, array $rights, bool $configured, bool $expected) {
    $sql = Mockery::mock(SqlGateway::class);
    $sql->allows('configured')->andReturn($configured);
    app()->instance(SqlGateway::class, $sql);

    $tool = fakeToolOf(ToolCategory::Accounting, ['accounting.mouvements.lire']);

    expect($tool->authorizedFor(mcpContextOf($permissions, $rights)))->toBe($expected);
})->with([
    'everything granted' => [['can_accounting' => true], ['accounting.mouvements.lire', 'societe.client.voir'], true, true],
    'gateway not configured' => [['can_accounting' => true], ['accounting.mouvements.lire'], false, false],
    'right missing' => [['can_accounting' => true], [], true, false],
    'permission missing' => [['can_sql' => true], ['accounting.mouvements.lire'], true, false],
    'use permission missing' => [['can_use' => false, 'can_accounting' => true], ['accounting.mouvements.lire'], true, false],
]);

it('requires the delete permission and the right for delete tools, whatever the write permission', function (array $permissions, array $rights, bool $expected) {
    $tool = fakeToolOf(ToolCategory::Delete, ['facture.supprimer']);

    expect($tool->authorizedFor(mcpContextOf($permissions, $rights)))->toBe($expected);
})->with([
    'delete without write' => [['can_delete' => true], ['facture.supprimer'], true],
    'delete with write' => [['can_delete' => true, 'can_write' => true], ['facture.supprimer'], true],
    'write without delete' => [['can_write' => true, 'can_sql' => true, 'can_accounting' => true], ['facture.supprimer'], false],
    'right missing' => [['can_delete' => true], ['facture.creer'], false],
    'use permission missing' => [['can_use' => false, 'can_delete' => true], ['facture.supprimer'], false],
]);

it('runs a delete tool only for a user holding the delete permission', function (array $permissions, bool $runs) {
    app()->instance(McpContext::class, mcpContextOf($permissions, ['facture.supprimer']));

    $response = fakeToolOf(ToolCategory::Delete, ['facture.supprimer'])->handle(new Request());

    expect($response->isError())->toBe(! $runs)
        ->and((string) $response->content())->toBe($runs ? 'ran' : 'The tool [' . fakeToolOf(ToolCategory::Delete, [])->name() . '] is not available to the current user.');
})->with([
    'granted' => [['can_delete' => true], true],
    'write only' => [['can_write' => true], false],
]);

it('does not consult the SQL gateway for REST tools', function () {
    $sql = Mockery::mock(SqlGateway::class);
    $sql->shouldNotReceive('configured');
    app()->instance(SqlGateway::class, $sql);

    expect(fakeToolOf(ToolCategory::Read, [])->authorizedFor(mcpContextOf([], [])))->toBeTrue()
        ->and(fakeToolOf(ToolCategory::Write, [])->authorizedFor(mcpContextOf(['can_write' => true], [])))->toBeTrue()
        ->and(fakeToolOf(ToolCategory::Delete, [])->authorizedFor(mcpContextOf(['can_delete' => true], [])))->toBeTrue();
});

it('annotates a tool after its category', function (ToolCategory $category, array $expected) {
    expect(fakeToolOf($category, [])->annotations())->toBe($expected);
})->with(fn(): array => collect(ToolCategory::cases())->mapWithKeys(fn(ToolCategory $category): array => [$category->value => [$category, match ($category) {
    ToolCategory::Read, ToolCategory::Sql, ToolCategory::Accounting => ['readOnlyHint' => true, 'openWorldHint' => false],
    ToolCategory::Write, ToolCategory::Delete => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false],
}]])->all());

it('is available only on the Dolibarr versions it declares', function (?string $version, bool $expected) {
    $tool = new #[RequiresDolibarr(min: '20.0', max: '23')] class extends DolibarrTool {
        public function category(): ToolCategory
        {
            return ToolCategory::Read;
        }

        public function requiredRights(): array
        {
            return [];
        }

        protected function run(Request $request, McpContext $context): Response
        {
            return Response::text('ran');
        }
    };

    expect($tool->authorizedFor(mcpContextOf([], [], $version)))->toBe($expected);
})->with([
    'below the minimum' => ['19.0.6', false],
    'on the minimum' => ['20.0.0', true],
    'last release of the maximum' => ['23.0.3', true],
    'above the maximum' => ['24.0.0', false],
    'unknown version, taken for the newest' => [null, false],
]);

it('is available on every version without a declaration', function (?string $version) {
    expect(fakeToolOf(ToolCategory::Read, [])->authorizedFor(mcpContextOf([], [], $version)))->toBeTrue();
})->with(['12.0.0', '24.0.0', null]);

it('varies its rights with the version of the request being served', function (string $version, bool $expected) {
    $tool = new class extends DolibarrTool {
        public function category(): ToolCategory
        {
            return ToolCategory::Read;
        }

        public function requiredRights(): array
        {
            return [$this->version()->pick(['14' => 'old.lire', '22' => 'new.read'])];
        }

        protected function run(Request $request, McpContext $context): Response
        {
            return Response::text('ran');
        }
    };

    $context = mcpContextOf([], ['new.read'], $version);
    app()->instance(McpContext::class, $context);

    expect($tool->authorizedFor($context))->toBe($expected);
})->with([
    'before the right was renamed' => ['21.0.0', false],
    'after' => ['22.0.1', true],
]);

it('exposes the request context only while it is bound', function () {
    expect(McpContext::current())->toBeNull();

    $context = mcpContextOf([], []);
    app()->instance(McpContext::class, $context);

    expect(McpContext::current())->toBe($context);
});
