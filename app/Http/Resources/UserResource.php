<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A local user as the administration interface sees it. The API key is
 * reduced to whether one is stored.
 *
 * @mixin User
 *
 * @property User $resource
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'dolibarr_id' => $this->resource->dolibarr_id,
            'login' => $this->resource->login,
            'name' => $this->resource->name,
            'email' => $this->resource->email,
            'is_admin' => $this->resource->is_admin,
            'can_use' => $this->resource->can_use,
            'can_write' => $this->resource->can_write,
            'can_delete' => $this->resource->can_delete,
            'can_sql' => $this->resource->can_sql,
            'can_accounting' => $this->resource->can_accounting,
            // The hash tells the same without decrypting the key.
            'has_api_key' => $this->resource->api_key_hash !== null,
            'last_seen_at' => $this->resource->last_seen_at?->toIso8601String(),
        ];
    }
}
