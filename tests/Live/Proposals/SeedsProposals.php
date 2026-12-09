<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Live\Proposals;

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\DolibarrDates;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Live\Support\RecordingClient;

/**
 * Creates the third party and the commercial proposals a live proposal
 * test needs, through the raw client, and deletes them afterwards.
 *
 * Proposals are brought to a status through the API actions themselves
 * (validate, close, setinvoiced), never by writing the status. Records
 * created by a tool under test are handed over with track() so the same
 * clean-up deletes them: orders first, then proposals, then third parties.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait SeedsProposals
{
    /** @var array<string, list<int>> Created records by API path, deleted in this order. */
    protected array $seeded = ['orders' => [], 'proposals' => [], 'thirdparties' => []];

    /** Third party of the seeded proposals, created on first use. */
    protected ?int $seededCustomer = null;

    /**
     * Third party the seeded proposals are for.
     */
    protected function seedCustomer(): int
    {
        return $this->seededCustomer ??= $this->track('thirdparties', (int) $this->raw->post('thirdparties', [
            'name' => 'MCP live test proposals ' . Str::random(8),
            'client' => 0,
            'status' => 1,
        ]));
    }

    /**
     * Create a proposal dated today with the given lines, then bring it to
     * the given status. Its PDF model is a core one, so a document builds
     * whatever model the instance is set to.
     *
     * @param  'draft'|'validated'|'signed'|'not_signed'|'billed'  $status
     * @param  list<array<string, mixed>>|null  $lines  Two plain lines when null
     * @param  int|null  $customer  Third party of the proposal, the seeded one when null
     */
    protected function seedProposal(string $status = 'draft', ?array $lines = null, ?int $customer = null): int
    {
        $lines ??= [
            ['desc' => 'MCP live test line A', 'qty' => 2, 'subprice' => 100, 'tva_tx' => 0],
            ['desc' => 'MCP live test line B', 'qty' => 1, 'subprice' => 50, 'tva_tx' => 0, 'product_type' => 1],
        ];

        // Ranks past the number of lines keep their order, as create_proposal sends them.
        $id = $this->track('proposals', (int) $this->raw->post('proposals', [
            'socid' => $customer ?? $this->seedCustomer(),
            'date' => app(DolibarrDates::class)->today()->getTimestamp(),
            'note_public' => 'MCP live test proposals',
            'model_pdf' => 'azur',
            'lines' => array_map(fn(array $line, int $i): array => $line + ['rang' => count($lines) + $i + 1], $lines, array_keys($lines)),
        ]));

        if ($status !== 'draft') {
            $this->raw->post("proposals/{$id}/validate");
        }

        match ($status) {
            'signed' => $this->raw->post("proposals/{$id}/close", ['status' => 2]),
            'not_signed' => $this->raw->post("proposals/{$id}/close", ['status' => 3]),
            'billed' => [$this->raw->post("proposals/{$id}/close", ['status' => 2]), $this->raw->post("proposals/{$id}/setinvoiced")],
            default => null,
        };

        return $id;
    }

    /**
     * Make the tools run as the restricted user of the instance: a non
     * administrator without societe.client.voir, sales representative of
     * the third parties in DOLIBARR_LIVE_RESTRICTED_SOCIDS. The raw client
     * keeps the administrator key, for seeding and clean-up. Skips the test
     * when the instance has no such user.
     *
     * @return list<int> Third parties the restricted user may see
     */
    protected function actAsRestrictedUser(): array
    {
        $key = env('DOLIBARR_LIVE_RESTRICTED_KEY');
        $socids = array_values(array_filter(array_map(intval(...), explode(',', (string) env('DOLIBARR_LIVE_RESTRICTED_SOCIDS')))));

        if (! is_string($key) || $key === '' || $socids === []) {
            $this->markTestSkipped('DOLIBARR_LIVE_RESTRICTED_KEY and DOLIBARR_LIVE_RESTRICTED_SOCIDS are not set.');
        }

        $url = (string) env('DOLIBARR_LIVE_URL');
        $identity = app(IdentityResolver::class)->resolve($key, $url, fresh: true);

        expect($identity->hasRight('societe.client.voir'))->toBeFalse('The restricted user sees every third party.');

        $user = User::factory()->create([
            'dolibarr_id' => $identity->id,
            'login' => $identity->login,
            'api_key' => $key,
            'can_write' => true,
            'can_delete' => true,
        ])->refresh();

        $this->dolibarr = new RecordingClient(app(DolibarrClientFactory::class)->forKey($key, $url));
        app()->instance(McpContext::class, new McpContext($user, $identity, $this->dolibarr, app(McpContext::class)->version));

        return $socids;
    }

    /**
     * Remember a record for deletion.
     *
     * @param  'orders'|'proposals'|'thirdparties'  $path
     */
    protected function track(string $path, int $id): int
    {
        expect($id)->toBeGreaterThan(0);
        $this->seeded[$path][] = $id;

        return $id;
    }

    /**
     * Delete every record created, check each one is gone and report it. A
     * record already deleted by the test is only checked.
     *
     * Other suites write to the same instances at the same time, and
     * Dolibarr answers a deadlock with a 500, or with a success while it
     * rolls the deletion back: a record still present is deleted once more.
     */
    protected function deleteSeeds(): void
    {
        foreach ($this->seeded as $path => $ids) {
            foreach (array_reverse(array_unique($ids)) as $id) {
                foreach ([1, 2] as $attempt) {
                    try {
                        $this->raw->delete("{$path}/{$id}");
                        $this->raw->get("{$path}/{$id}");
                    } catch (DolibarrApiException $e) {
                        if ($e->status === 404) {
                            break;
                        }

                        expect($attempt === 1)->toBeTrue("Deleting {$path}/{$id} failed: {$e->getMessage()}");
                    }

                    usleep(500_000);
                }

                fwrite(STDERR, "Live suite: created and deleted {$path}/{$id}\n");

                expect(fn() => $this->raw->get("{$path}/{$id}"))->toThrow(DolibarrApiException::class);
            }
        }

        $this->seeded = ['orders' => [], 'proposals' => [], 'thirdparties' => []];
        $this->seededCustomer = null;
    }
}
