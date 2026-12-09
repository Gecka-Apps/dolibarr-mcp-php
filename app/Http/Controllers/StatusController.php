<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers;

use App\Support\InstallCode;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Tells the interface which screen to open: installation, sign-in or the
 * administration pages.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class StatusController extends Controller
{
    /**
     * Version, installation and session state.
     *
     * While the server is not installed, the installation code file is
     * created here, so it exists by the time the installation screen asks
     * for it.
     */
    public function __invoke(Settings $settings, InstallCode $code): JsonResponse
    {
        $installed = $settings->installed();

        if (! $installed) {
            $code->ensure();
        }

        return response()->json([
            'version' => config('app.version'),
            'installed' => $installed,
            'authenticated' => Auth::check(),
        ]);
    }
}
