<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Live\Invoices\Support;

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Live\Support\RecordingClient;
use Throwable;

/**
 * Creates the third parties and invoices a live invoice test works on,
 * through the raw client, and deletes them afterwards.
 *
 * Every record is named "MCP live test invoices" so a leftover is easy to
 * find. A validated, unpaid invoice is set back to draft before its
 * deletion; a paid one cannot be deleted and is reported as left behind.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait ManagesLiveInvoices
{
    /** @var list<int> Invoices to delete, newest last. */
    protected array $liveInvoices = [];

    /** @var list<int> Third parties to delete. */
    protected array $liveThirdParties = [];

    /** @var list<int> Projects to delete. */
    protected array $liveProjects = [];

    /**
     * Create a customer for the test.
     */
    protected function liveCustomer(): int
    {
        $create = fn(): int => (int) $this->raw->post('thirdparties', [
            'name' => 'MCP live test invoices ' . Str::random(6),
            'client' => 1,
            'code_client' => '-1',
            'status' => 1,
        ]);

        $id = retry(3, $create, 200, $this->concurrentWriteFailure(...));
        $this->liveThirdParties[] = $id;

        return $id;
    }

    /**
     * Create a draft invoice for a customer, with two free-text lines by
     * default, ranked as create_invoice ranks them.
     *
     * @param  list<array<string, mixed>>|null  $lines
     */
    protected function liveDraftInvoice(int $customerId, ?array $lines = null): int
    {
        $lines ??= [
            ['desc' => 'MCP live test service', 'qty' => 2, 'subprice' => 1000, 'tva_tx' => 11, 'product_type' => 1],
            ['desc' => 'MCP live test goods', 'qty' => 1, 'subprice' => 500, 'tva_tx' => 22, 'product_type' => 0],
        ];
        $lines = array_map(fn(array $line, int $index): array => [...$line, 'rang' => count($lines) + $index + 1], $lines, array_keys($lines));

        return $this->trackInvoice((int) $this->raw->post('invoices', ['socid' => $customerId, 'lines' => $lines]));
    }

    /**
     * Remember an invoice created by a tool, for deletion.
     */
    protected function trackInvoice(int $id): int
    {
        $this->liveInvoices[] = $id;

        return $id;
    }

    /**
     * Create a project of a third party, or of none.
     */
    protected function liveProject(?int $thirdPartyId): int
    {
        $id = (int) $this->raw->post('projects', array_filter([
            'ref' => 'MCP-LIVE-' . Str::upper(Str::random(8)),
            'title' => 'MCP live test invoices',
            'socid' => $thirdPartyId,
        ]));
        $this->liveProjects[] = $id;

        return $id;
    }

    /**
     * Make the caller look like a user who sees only the third parties
     * they are sales representative of. Dolibarr still answers with the
     * administrator key, so only the requests the tools build change.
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
     * Call the tools as the restricted user of DOLIBARR_LIVE_RESTRICTED_KEY,
     * who lacks societe.client.voir and represents the third parties of
     * DOLIBARR_LIVE_RESTRICTED_SOCIDS, or skip the test. The raw client
     * keeps the administrator key.
     *
     * @return list<int> The third parties the user represents
     */
    protected function connectAsRestrictedUser(): array
    {
        $key = env('DOLIBARR_LIVE_RESTRICTED_KEY');
        $socids = array_values(array_filter(array_map(intval(...), explode(',', (string) env('DOLIBARR_LIVE_RESTRICTED_SOCIDS')))));

        if (! is_string($key) || $key === '' || $socids === []) {
            $this->markTestSkipped('DOLIBARR_LIVE_RESTRICTED_KEY and DOLIBARR_LIVE_RESTRICTED_SOCIDS are not set.');
        }

        $url = (string) env('DOLIBARR_LIVE_URL');
        $identity = app(IdentityResolver::class)->resolve($key, $url, fresh: true);

        expect($identity->hasRight('societe.client.voir'))->toBeFalse('The restricted key may see every third party.');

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
     * Validate a draft invoice through the raw client.
     */
    protected function liveValidate(int $id): void
    {
        $this->raw->post("invoices/{$id}/validate");
    }

    /**
     * Delete what the test created, newest first, and report it.
     */
    protected function deleteLiveRecords(): void
    {
        foreach (array_reverse($this->liveInvoices) as $id) {
            try {
                $this->raw->get("invoices/{$id}");
            } catch (DolibarrApiException) {
                continue;
            }

            $this->deleteLiveRecord("invoice {$id}", function () use ($id): void {
                if (($this->raw->get("invoices/{$id}")['status'] ?? '0') === '1') {
                    $this->raw->post("invoices/{$id}/settodraft");
                }

                $this->raw->delete("invoices/{$id}");

                try {
                    $this->raw->get("invoices/{$id}");
                } catch (DolibarrApiException $e) {
                    if ($e->status === 404) {
                        return;
                    }
                }

                throw new DolibarrApiException("Invoice {$id} is still there after its deletion", 500);
            });
        }

        foreach ($this->liveProjects as $id) {
            $this->deleteLiveRecord("project {$id}", fn() => $this->raw->delete("projects/{$id}"));
        }

        foreach ($this->liveThirdParties as $id) {
            $this->deleteLiveRecord("third party {$id}", fn() => $this->raw->delete("thirdparties/{$id}"));
        }
    }

    /**
     * Whether a write failed on a conflict with another client writing the
     * same table: MariaDB then answers "Record has changed since last
     * read" (error 1020), which Dolibarr turns into an HTTP 500.
     */
    private function concurrentWriteFailure(Throwable $e): bool
    {
        return $e instanceof DolibarrApiException && $e->status === 500;
    }

    /**
     * Run one deletion and report it, or report the record left behind.
     */
    private function deleteLiveRecord(string $record, callable $delete): void
    {
        try {
            retry(3, $delete, 200, $this->concurrentWriteFailure(...));
            fwrite(STDERR, "Live suite: deleted {$record}\n");
        } catch (DolibarrApiException $e) {
            fwrite(STDERR, "Live suite: LEFT BEHIND {$record}: {$e->getMessage()}\n");
        }
    }
}
