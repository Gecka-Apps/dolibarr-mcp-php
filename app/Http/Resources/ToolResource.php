<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Tool;

/**
 * An MCP tool as tools/list names and describes it, with the domain folder
 * it lives in under app/Mcp/Tools.
 *
 * @property Tool $resource
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class ToolResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'name' => $this->resource->name(),
            'title' => $this->resource->title(),
            'description' => $this->resource->description(),
            'domain' => Str::of($this->resource::class)->after('App\\Mcp\\Tools\\')->before('\\')->toString(),
        ];
    }
}
