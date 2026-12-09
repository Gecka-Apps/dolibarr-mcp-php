<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers;

use App\Dolibarr\Contracts\SqlGateway;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Exceptions\SqlUnavailableException;
use App\Http\Requests\UpdateSettingsRequest;
use App\Http\Resources\SettingsResource;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Instance settings: the Dolibarr URL and time zone, and the direct
 * database connection.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class SettingsController extends Controller
{
    /**
     * The current settings.
     */
    public function show(Settings $settings): SettingsResource
    {
        return SettingsResource::make($settings);
    }

    /**
     * Replace the settings.
     *
     * A new Dolibarr URL erases every stored API key, since each belongs to
     * the previous instance; users keep their permissions and sign in again
     * with a key of the new one. The administrator who made the change stays
     * signed in with the key they proved on the new instance.
     */
    public function update(UpdateSettingsRequest $request, Settings $settings): SettingsResource
    {
        $identity = $request->newInstanceIdentity();

        $admin = DB::transaction(function () use ($request, $settings, $identity): ?User {
            foreach ($request->settings() as $key => $value) {
                $settings->set($key, $value);
            }

            return $identity === null ? null : $this->rebind($identity, $request->apiKey());
        });

        if ($admin !== null && ! $admin->is($request->user())) {
            Auth::login($admin);
            $request->session()->regenerate();
        }

        return SettingsResource::make($settings);
    }

    /**
     * Try the stored database connection.
     */
    public function testDatabase(SqlGateway $sql, Settings $settings): JsonResponse
    {
        try {
            $sql->select('SELECT 1');
        } catch (SqlUnavailableException $exception) {
            return response()->json([
                'ok' => false,
                'message' => $this->withoutPassword($exception->getMessage(), $settings->get(Settings::DB_PASSWORD)),
            ]);
        }

        return response()->json(['ok' => true, 'message' => __('The connection works.')]);
    }

    /**
     * Erase every stored key and store the one of the administrator of the
     * new instance, on their existing record when one has their Dolibarr id.
     */
    protected function rebind(DolibarrIdentity $identity, string $apiKey): User
    {
        // A mass update skips the model events that keep the hash in step.
        User::query()->update(['api_key' => null, 'api_key_hash' => null]);

        $admin = User::query()->firstOrNew(['dolibarr_id' => $identity->id], [
            'can_use' => true,
            'can_write' => false,
            'can_delete' => false,
            'can_sql' => false,
            'can_accounting' => false,
        ]);

        $admin->fill([
            'login' => $identity->login,
            'name' => $identity->name,
            'email' => $identity->email,
            'is_admin' => true,
            'api_key' => $apiKey,
        ])->save();

        return $admin;
    }

    /**
     * Mask the password in a driver message, which can quote the DSN or
     * the credentials it was given.
     */
    protected function withoutPassword(string $message, ?string $password): string
    {
        return $password === null || $password === '' ? $message : str_replace($password, '********', $message);
    }
}
