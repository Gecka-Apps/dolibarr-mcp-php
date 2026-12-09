<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Change of account from the OAuth consent screen. The authorization
 * request to resume after the new sign-in must be a path of this server's
 * authorization endpoint, so the sign-in page cannot be turned into a
 * redirect to another site.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class SwitchAccountRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'redirect' => ['required', 'string', 'max:4096', 'starts_with:' . route('passport.authorizations.authorize', absolute: false) . '?'],
        ];
    }

    /**
     * The authorization request to resume.
     */
    public function authorizationRequest(): string
    {
        return $this->string('redirect')->toString();
    }
}
