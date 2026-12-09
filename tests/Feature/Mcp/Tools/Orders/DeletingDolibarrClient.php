<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature\Mcp\Tools\Orders;

use App\Dolibarr\Exceptions\DolibarrApiException;
use Tests\Feature\Mcp\Support\FakeDolibarrClient;

/**
 * Fake client whose deletions take effect: once a path is deleted, a GET
 * of it answers 404, unless the test asked for the deletion to be lost.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class DeletingDolibarrClient extends FakeDolibarrClient
{
    /** Whether a deletion leaves the object in place, as a rolled back one does. */
    public bool $loseDeletions = false;

    /**
     * {@inheritDoc}
     */
    public function delete(string $path): mixed
    {
        $result = parent::delete($path);

        if (! $this->loseDeletions) {
            $this->respond('GET', $path, new DolibarrApiException('Not Found', 404));
        }

        return $result;
    }
}
