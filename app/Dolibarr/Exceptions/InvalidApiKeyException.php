<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Exceptions;

/**
 * Dolibarr does not accept the API key, or its owner is disabled.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class InvalidApiKeyException extends DolibarrApiException {}
