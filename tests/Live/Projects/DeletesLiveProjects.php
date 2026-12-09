<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Live\Projects;

use App\Dolibarr\Exceptions\DolibarrApiException;

/**
 * Deletes the projects a live test created, through the raw client.
 *
 * Dolibarr answers "Project deleted" even when the deletion rolls back,
 * which happens when another transaction changes a row it reads at the
 * same time. Each project is therefore read back after its deletion, and
 * the deletion tried again until the project is gone.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait DeletesLiveProjects
{
    /**
     * Delete a project for good, unless it is already gone, reporting its
     * id on the error output.
     */
    protected function deleteLiveProject(int $id): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            try {
                $this->raw->delete("projects/{$id}");
            } catch (DolibarrApiException $e) {
                if ($e->status !== 404) {
                    throw $e;
                }
            }

            try {
                $this->raw->get("projects/{$id}");
            } catch (DolibarrApiException $e) {
                expect($e->status)->toBe(404);
                fwrite(STDERR, "Live suite: created and deleted project {$id}\n");

                return;
            }

            usleep(200_000 * $attempt);
        }

        $this->fail("Project {$id} could not be deleted.");
    }
}
