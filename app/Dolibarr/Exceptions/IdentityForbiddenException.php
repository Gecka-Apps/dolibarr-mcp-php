<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Exceptions;

/**
 * Dolibarr accepts the API key but refuses to tell who owns it: GET
 * users/info answers 403.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class IdentityForbiddenException extends DolibarrApiException {}
