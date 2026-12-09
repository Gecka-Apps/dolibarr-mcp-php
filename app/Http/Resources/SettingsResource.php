<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Resources;

use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The instance settings. The database password is reduced to whether one
 * is stored.
 *
 * @property Settings $resource
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class SettingsResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * Unset database fields are null: the SQL gateway applies its own
     * defaults for them.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $settings = $this->resource;
        $port = $settings->get(Settings::DB_PORT);
        $entity = $settings->get(Settings::DB_ENTITY);

        return [
            'dolibarr_url' => $settings->dolibarrUrl(),
            'timezone' => $settings->dolibarrTimezone(),
            'db' => [
                'host' => $settings->get(Settings::DB_HOST),
                'port' => $port === null ? null : (int) $port,
                'database' => $settings->get(Settings::DB_DATABASE),
                'username' => $settings->get(Settings::DB_USERNAME),
                'prefix' => $settings->get(Settings::DB_PREFIX),
                'ssl_mode' => $settings->get(Settings::DB_SSL_MODE),
                'entity' => $entity === null ? null : (int) $entity,
                'has_password' => $settings->get(Settings::DB_PASSWORD) !== null,
            ],
            'db_configured' => $settings->databaseConfigured(),
        ];
    }
}
