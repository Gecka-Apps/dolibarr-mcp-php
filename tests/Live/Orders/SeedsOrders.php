<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Live\Orders;

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use App\Models\User;
use Tests\Live\Support\RecordingClient;
use Illuminate\Support\Str;
use Throwable;

/**
 * Creates the third parties, customer orders and supplier orders a live
 * order test needs, through the raw client, and deletes them afterwards.
 *
 * A status other than draft is forced through PUT, which Dolibarr writes
 * as is: the API offers no way to cancel an order or to reach some of the
 * supplier order statuses otherwise.
 *
 * Records created by a tool under test are handed over with track() so
 * the same clean-up deletes them.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait SeedsOrders
{
    /** @var array<string, list<int>> Created records by API path, deleted in reverse order of kinds. */
    protected array $seeded = ['orders' => [], 'supplierorders' => [], 'thirdparties' => []];

    /** Client of the restricted user, outside the recording. */
    protected DolibarrClient $restrictedRaw;

    /**
     * Create a third party that is both customer and supplier.
     */
    protected function seedThirdParty(): int
    {
        $id = (int) $this->retryingConflicts(fn(): mixed => $this->raw->post('thirdparties', [
            'name' => 'MCP live test orders ' . Str::random(8),
            'client' => 1,
            'fournisseur' => 1,
            'code_client' => '-1',
            'code_fournisseur' => '-1',
            'status' => 1,
        ]));

        return $this->track('thirdparties', $id);
    }

    /**
     * Run the seeding of a test, deleting what it created when it fails
     * halfway: a test whose set-up throws never reaches its clean-up.
     */
    protected function seeding(callable $seed): void
    {
        try {
            $seed();
        } catch (Throwable $e) {
            $this->deleteSeeds();

            throw $e;
        }
    }

    /**
     * Run a write, trying again when Dolibarr answers 500. Other suites
     * writing to the same instance at the same time make Dolibarr hand out
     * one generated customer code twice, or hit an InnoDB deadlock; both
     * end in a 500 that a second attempt does not meet.
     */
    protected function retryingConflicts(callable $write): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $write();
            } catch (DolibarrApiException $e) {
                if ($e->status !== 500 || $attempt === 4) {
                    throw $e;
                }

                usleep(random_int(200_000, 800_000) * $attempt);
            }
        }
    }

    /**
     * Create a customer order with the given header fields and lines, then
     * force its status when one is given.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array<string, mixed>>  $lines
     */
    protected function seedOrder(int $customer, array $fields = [], array $lines = [], ?int $status = null): int
    {
        $id = $this->track('orders', (int) $this->retryingConflicts(fn(): mixed => $this->raw->post('orders', ['socid' => $customer, 'date' => time(), ...$fields])));

        foreach ($lines as $line) {
            $this->retryingConflicts(fn(): mixed => $this->raw->post("orders/{$id}/lines", $line));
        }

        if ($status !== null) {
            $this->retryingConflicts(fn(): mixed => $this->raw->put("orders/{$id}", ['status' => $status]));
        }

        return $id;
    }

    /**
     * Create a supplier order with the given fields, inline lines
     * included, then force its status when one is given.
     *
     * @param  array<string, mixed>  $fields
     */
    protected function seedSupplierOrder(int $supplier, array $fields = [], ?int $status = null): int
    {
        $id = $this->track('supplierorders', (int) $this->retryingConflicts(fn(): mixed => $this->raw->post('supplierorders', ['socid' => $supplier, ...$fields])));

        if ($status !== null) {
            $this->retryingConflicts(fn(): mixed => $this->raw->put("supplierorders/{$id}", ['status' => $status]));
        }

        return $id;
    }

    /**
     * Identifier and type (0 product, 1 service) of a product of the
     * catalogue, the first of the given type when one is given.
     *
     * @return array{id: int, type: int}
     */
    protected function catalogueProduct(?int $type = null): array
    {
        $query = ['limit' => 1, 'sortfield' => 't.rowid', 'properties' => 'id,type'];

        if ($type !== null) {
            $query['sqlfilters'] = "(t.fk_product_type:=:{$type})";
        }

        $product = $this->raw->list('products', $query)[0] ?? null;

        expect($product)->not->toBeNull('The instance has no product of the type asked.');

        return ['id' => (int) $product['id'], 'type' => (int) $product['type']];
    }

    /**
     * Serve the next calls as the same user deprived of the right to see
     * every third party, so the tools take the path of a user restricted
     * to their own third parties. Dolibarr itself still sees the key of an
     * administrator and restricts nothing.
     */
    protected function actAsRestrictedUser(): void
    {
        $context = app(McpContext::class);
        $identity = $context->identity;
        $rights = array_values(array_diff($identity->rights, ['societe.client.voir']));

        app()->instance(McpContext::class, new McpContext(
            $context->user,
            new DolibarrIdentity($identity->id, $identity->login, $identity->name, $identity->email, $identity->admin, $rights),
            $context->client,
            $context->version,
        ));
    }

    /**
     * Serve the next calls with the key of DOLIBARR_LIVE_RESTRICTED_KEY, a
     * user without the right to see every third party, or skip the test.
     * Returns the third parties that user is sales representative of, from
     * DOLIBARR_LIVE_RESTRICTED_SOCIDS. $this->raw stays the administrator
     * client, for seeding and clean-up; $this->restrictedRaw calls Dolibarr
     * as the restricted user outside the tools.
     *
     * @return list<int>
     */
    protected function connectAsRestrictedUser(): array
    {
        $url = (string) env('DOLIBARR_LIVE_URL');
        $key = env('DOLIBARR_LIVE_RESTRICTED_KEY');
        $socids = array_values(array_filter(array_map(intval(...), explode(',', (string) env('DOLIBARR_LIVE_RESTRICTED_SOCIDS')))));

        if (! is_string($key) || $key === '' || $socids === []) {
            $this->markTestSkipped('DOLIBARR_LIVE_RESTRICTED_KEY and DOLIBARR_LIVE_RESTRICTED_SOCIDS are not set.');
        }

        $identity = app(IdentityResolver::class)->resolve($key, $url, fresh: true);

        expect($identity->hasRight('societe.client.voir'))->toBeFalse('The restricted key may see every third party.');

        $user = User::factory()->create([
            'dolibarr_id' => $identity->id,
            'login' => $identity->login,
            'api_key' => $key,
            'can_write' => true,
            'can_delete' => true,
        ])->refresh();

        $this->restrictedRaw = app(DolibarrClientFactory::class)->forKey($key, $url);
        $this->dolibarr = new RecordingClient($this->restrictedRaw);
        app()->instance(McpContext::class, new McpContext($user, $identity, $this->dolibarr, app(McpContext::class)->version));

        return $socids;
    }

    /**
     * Remember a record for deletion.
     *
     * @param  'orders'|'supplierorders'|'thirdparties'  $path
     */
    protected function track(string $path, int $id): int
    {
        expect($id)->toBeGreaterThan(0);
        $this->seeded[$path][] = $id;

        return $id;
    }

    /**
     * Delete every record created, orders before third parties, check each
     * one is gone and report it. A record already deleted by the test is
     * only checked.
     *
     * Under concurrent writes Dolibarr can answer a deletion with success
     * after the database rolled it back (a write conflict on the file
     * index), so a record still there is deleted again.
     */
    protected function deleteSeeds(): void
    {
        foreach ($this->seeded as $path => $ids) {
            foreach (array_reverse(array_unique($ids)) as $id) {
                for ($attempt = 1; $attempt <= 3 && $this->stillExists("{$path}/{$id}"); $attempt++) {
                    try {
                        $this->retryingConflicts(fn(): mixed => $this->raw->delete("{$path}/{$id}"));
                    } catch (DolibarrApiException $e) {
                        expect($e->status)->toBe(404, "Deleting {$path}/{$id} failed: {$e->getMessage()}");
                    }
                }

                fwrite(STDERR, "Live suite: created and deleted {$path}/{$id}\n");

                expect($this->stillExists("{$path}/{$id}"))->toBeFalse("{$path}/{$id} survived its deletion.");
            }
        }

        $this->seeded = ['orders' => [], 'supplierorders' => [], 'thirdparties' => []];
    }

    /**
     * Whether Dolibarr still finds a record.
     */
    protected function stillExists(string $path): bool
    {
        try {
            $this->raw->get($path);
        } catch (DolibarrApiException $e) {
            expect($e->status)->toBe(404, "Reading {$path} failed: {$e->getMessage()}");

            return false;
        }

        return true;
    }
}
