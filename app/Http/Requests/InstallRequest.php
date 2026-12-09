<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests;

use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Http\Requests\Concerns\NormalisesDolibarrUrl;
use App\Rules\NotEncryptedApiKey;
use App\Support\InstallCode;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use LogicException;

/**
 * First connection: the installation code, the Dolibarr URL, the time zone
 * of the Dolibarr server and the API key of an administrator of that
 * instance. The key is checked against Dolibarr during validation, once
 * the code has matched.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class InstallRequest extends FormRequest
{
    use NormalisesDolibarrUrl;

    /**
     * Owner of the submitted key, once validation has passed.
     */
    protected ?DolibarrIdentity $identity = null;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'install_code' => ['required', 'string', 'max:64'],
            'dolibarr_url' => ['required', 'string', 'url:https', 'max:2048'],
            'timezone' => ['required', 'string', 'timezone'],
            'api_key' => ['required', 'string', 'max:255', new NotEncryptedApiKey()],
        ];
    }

    /**
     * Get the custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'dolibarr_url.url' => __('Enter an address starting with https://.'),
        ];
    }

    /**
     * Check the installation code, then resolve the key against the
     * submitted instance. Nothing is sent to that instance unless every
     * field is well formed and the code matches.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(IdentityResolver $identities, InstallCode $code): array
    {
        return [
            function (Validator $validator) use ($identities, $code): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $code->ensure();

                if (! $code->matches($this->string('install_code')->toString())) {
                    $validator->errors()->add('install_code', __('This is not the installation code of this server.'));

                    return;
                }

                try {
                    $this->identity = $identities->resolve($this->apiKey(), $this->dolibarrUrl(), fresh: true);
                } catch (InvalidApiKeyException) {
                    $validator->errors()->add('api_key', __('Dolibarr rejects this API key.'));
                } catch (IdentityForbiddenException) {
                    $validator->errors()->add('api_key', __('Dolibarr accepts this API key, but its user may not read their own user record.'));
                } catch (DolibarrApiException $exception) {
                    $validator->errors()->add('dolibarr_url', $this->unreachableMessage($exception));
                }
            },
        ];
    }

    /**
     * The submitted API key.
     */
    public function apiKey(): string
    {
        return $this->string('api_key')->toString();
    }

    /**
     * The submitted time zone of the Dolibarr server.
     */
    public function dolibarrTimezone(): string
    {
        return $this->string('timezone')->toString();
    }

    /**
     * Owner of the submitted key.
     */
    public function identity(): DolibarrIdentity
    {
        return $this->identity ?? throw new LogicException('The request has not been validated.');
    }
}
