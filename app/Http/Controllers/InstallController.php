<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers;

use App\Http\Requests\InstallRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\InstallCode;
use App\Support\PassportKeys;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds the server to a Dolibarr instance and registers the administrator
 * who performs the installation.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class InstallController extends Controller
{
    /**
     * Store the Dolibarr URL and time zone, create the administrator and
     * sign them in.
     *
     * The OAuth signing keys are created first when they are missing, so a
     * failure to write them leaves the server uninstalled. The installation
     * code is deleted once the server is bound.
     */
    public function __invoke(InstallRequest $request, Settings $settings, PassportKeys $keys, InstallCode $code): JsonResponse
    {
        $identity = $request->identity();

        abort_unless($identity->admin, Response::HTTP_FORBIDDEN, __('Only a Dolibarr administrator can install the server.'));

        $keys->ensure();

        $user = DB::transaction(function () use ($request, $settings, $identity): User {
            $settings->set(Settings::DOLIBARR_URL, $request->dolibarrUrl());
            $settings->set(Settings::DOLIBARR_TIMEZONE, $request->dolibarrTimezone());

            return User::query()->updateOrCreate(['dolibarr_id' => $identity->id], [
                'login' => $identity->login,
                'name' => $identity->name,
                'email' => $identity->email,
                'api_key' => $request->apiKey(),
                'is_admin' => true,
                'can_use' => true,
                'can_write' => false,
                'can_delete' => false,
                'can_sql' => false,
                'can_accounting' => false,
            ]);
        });

        $code->forget();

        Auth::login($user);
        $request->session()->regenerate();

        return UserResource::make($user)->response()->setStatusCode(Response::HTTP_CREATED);
    }
}
