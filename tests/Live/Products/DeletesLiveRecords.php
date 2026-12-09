<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Live\Products;

use App\Dolibarr\Exceptions\DolibarrApiException;

/**
 * Deletes the records a live test created, through the raw client.
 *
 * Suites running at the same time on one instance make MariaDB refuse a
 * deletion now and then ("Record has changed since last read", a
 * deadlock), which Dolibarr answers with an internal error: a deletion is
 * tried again, and one that already went through, now a 404, counts as
 * done. Every path is attempted, and the test fails naming what is left.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait DeletesLiveRecords
{
    /**
     * Delete each path, in the order given, and report each deletion.
     *
     * @param  list<string>  $paths  API paths such as "products/12"
     */
    protected function deleteLiveRecords(array $paths): void
    {
        $left = [];

        foreach ($paths as $path) {
            $error = null;

            for ($attempt = 1; $attempt <= 3; $attempt++) {
                try {
                    $this->raw->delete($path);
                    $error = null;

                    break;
                } catch (DolibarrApiException $e) {
                    if ($e->status === 404 && $attempt > 1) {
                        $error = null;

                        break;
                    }

                    $error = $e;

                    if ($e->status < 500) {
                        break;
                    }

                    usleep(500_000);
                }
            }

            if ($error === null) {
                fwrite(STDERR, "Live suite: created and deleted {$path}\n");
            } else {
                $left[] = "{$path} ({$error->getMessage()})";
            }
        }

        expect($left)->toBe([], 'Left behind: ' . implode(', ', $left));
    }
}
