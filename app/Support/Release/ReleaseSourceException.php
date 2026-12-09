<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

use RuntimeException;

/**
 * The release source could not answer. The reason is one of the constants,
 * which the administration interface words for the reader.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class ReleaseSourceException extends RuntimeException
{
    /**
     * The source allows no more anonymous requests for now.
     */
    public const RATE_LIMITED = 'rate_limited';

    /**
     * No connection, a timeout or an answer in the 5xx range.
     */
    public const UNREACHABLE = 'unreachable';

    /**
     * The repository has no published release.
     */
    public const NO_RELEASE = 'no_release';

    /**
     * An answer that is not what the source documents.
     */
    public const INVALID = 'invalid';

    /**
     * Create the exception.
     */
    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($detail === '' ? $reason : "{$reason}: {$detail}");
    }

    /**
     * Whether trying again later may succeed.
     */
    public function transient(): bool
    {
        return $this->reason === self::UNREACHABLE || $this->reason === self::RATE_LIMITED;
    }
}
