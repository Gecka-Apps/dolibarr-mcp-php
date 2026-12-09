<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

use RuntimeException;

/**
 * A release zip whose signatures could not be verified.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class InvalidReleaseSignatureException extends RuntimeException {}
