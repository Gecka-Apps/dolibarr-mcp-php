<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests;

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Http\Resources\DolibarrUserResource;
use App\Models\User;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Registration of a Dolibarr user who has not connected yet. The record
 * is fetched from Dolibarr during validation; only its id comes from the
 * request.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class StoreUserRequest extends FormRequest
{
    /**
     * Fields of the Dolibarr user, once validation has passed.
     *
     * @var array{dolibarr_id: int, login: string, name: string|null, email: string|null, is_admin: bool, active: bool}|null
     */
    protected ?array $dolibarrUser = null;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'dolibarr_id' => ['required', 'integer', 'min:1', 'unique:users,dolibarr_id'],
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
            'dolibarr_id.unique' => __('This Dolibarr user is already registered.'),
        ];
    }

    /**
     * Look the user up in Dolibarr with the administrator's own key.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(DolibarrClientFactory $clients, #[CurrentUser] User $admin): array
    {
        return [
            function (Validator $validator) use ($clients, $admin): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                try {
                    $record = $clients->forUser($admin)->get('users/' . $this->integer('dolibarr_id'));
                } catch (DolibarrApiException $exception) {
                    abort_unless($exception->status === Response::HTTP_NOT_FOUND, Response::HTTP_BAD_GATEWAY, __('Dolibarr cannot be queried.'));
                    $record = null;
                }

                if (! is_array($record) && ! is_object($record)) {
                    $validator->errors()->add('dolibarr_id', __('This user does not exist in Dolibarr.'));

                    return;
                }

                $this->dolibarrUser = DolibarrUserResource::fromDolibarr($record);
            },
        ];
    }

    /**
     * Fields of the Dolibarr user.
     *
     * @return array{dolibarr_id: int, login: string, name: string|null, email: string|null, is_admin: bool, active: bool}
     */
    public function dolibarrUser(): array
    {
        return $this->dolibarrUser ?? throw new LogicException('The request has not been validated.');
    }
}
