<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Change of the permissions granted to a user on the MCP server.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class UpdateUserRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'can_use' => ['sometimes', 'boolean'],
            'can_write' => ['sometimes', 'boolean'],
            'can_delete' => ['sometimes', 'boolean'],
            'can_sql' => ['sometimes', 'boolean'],
            'can_accounting' => ['sometimes', 'boolean'],
        ];
    }
}
