<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests;

use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Rules\NotEncryptedApiKey;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-in with a Dolibarr API key, checked against the configured
 * instance during validation.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class LoginRequest extends FormRequest
{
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
            'api_key' => ['required', 'string', 'max:255', new NotEncryptedApiKey()],
        ];
    }

    /**
     * Resolve the key, bypassing the identity cache since the answer gates
     * the session.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(IdentityResolver $identities): array
    {
        return [
            function (Validator $validator) use ($identities): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                try {
                    $this->identity = $identities->resolve($this->apiKey(), fresh: true);
                } catch (InvalidApiKeyException) {
                    $validator->errors()->add('api_key', __('Dolibarr rejects this API key.'));
                } catch (IdentityForbiddenException) {
                    $validator->errors()->add('api_key', __('Dolibarr accepts this API key, but its user may not read their own user record.'));
                } catch (DolibarrApiException $exception) {
                    abort(Response::HTTP_SERVICE_UNAVAILABLE, $this->failureMessage($exception));
                }
            },
        ];
    }

    /**
     * Message for a Dolibarr that cannot check the key, with the reason
     * the client gave when it has one.
     */
    protected function failureMessage(DolibarrApiException $exception): string
    {
        return match (true) {
            $exception->reason === null && $exception->status === 0 => __('Dolibarr cannot be reached.'),
            $exception->reason === null => __('Dolibarr answers with HTTP :status.', ['status' => $exception->status]),
            $exception->status === 0 => __('Dolibarr cannot be reached: :reason', ['reason' => $exception->reason]),
            default => __('Dolibarr answers with HTTP :status: :reason', ['status' => $exception->status, 'reason' => $exception->reason]),
        };
    }

    /**
     * The submitted API key.
     */
    public function apiKey(): string
    {
        return $this->string('api_key')->toString();
    }

    /**
     * Owner of the submitted key.
     */
    public function identity(): DolibarrIdentity
    {
        return $this->identity ?? throw new LogicException('The request has not been validated.');
    }
}
