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
use App\Support\Settings;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Replacement of the instance settings: the Dolibarr URL, the time zone of
 * the Dolibarr server and the direct database connection. A null time
 * zone leaves it unchosen.
 *
 * A new Dolibarr URL comes with the API key of an administrator of that
 * instance, checked as at installation. A new database host or port comes
 * with the password, or with an empty one: the stored password is never
 * sent to another server.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class UpdateSettingsRequest extends FormRequest
{
    use NormalisesDolibarrUrl;

    /**
     * Setting keys of the database connection, by request field.
     */
    protected const DB_FIELDS = [
        'host' => Settings::DB_HOST,
        'port' => Settings::DB_PORT,
        'database' => Settings::DB_DATABASE,
        'username' => Settings::DB_USERNAME,
        'password' => Settings::DB_PASSWORD,
        'prefix' => Settings::DB_PREFIX,
        'ssl_mode' => Settings::DB_SSL_MODE,
        'entity' => Settings::DB_ENTITY,
    ];

    /**
     * Owner of the submitted key on the new instance, once validation has
     * passed with a new Dolibarr URL.
     */
    protected ?DolibarrIdentity $identity = null;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(Settings $settings): array
    {
        return [
            'dolibarr_url' => ['required', 'string', 'url:https', 'max:2048'],
            'api_key' => [Rule::requiredIf(fn(): bool => $this->changesDolibarrUrl($settings)), 'nullable', 'string', 'max:255', new NotEncryptedApiKey()],
            'timezone' => ['present', 'nullable', 'string', 'timezone'],
            'db' => ['present', 'nullable', 'array'],
            'db.host' => ['required_with:db', 'string', 'max:255'],
            'db.port' => ['nullable', 'integer', 'between:1,65535'],
            'db.database' => ['required_with:db', 'string', 'max:255'],
            'db.username' => ['required_with:db', 'string', 'max:255'],
            'db.password' => [Rule::when($this->movesDatabase($settings), 'present', 'sometimes'), 'nullable', 'string', 'max:255'],
            'db.prefix' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9_]+$/'],
            'db.ssl_mode' => ['nullable', Rule::in(['disabled', 'required', 'verify_ca', 'verify_identity'])],
            'db.entity' => ['nullable', 'integer', 'min:1'],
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
            'api_key.required' => __('Enter the API key of an administrator of the new Dolibarr.'),
            'db.password.present' => __('Enter the password again: it is not kept when the host or port changes.'),
        ];
    }

    /**
     * Check a new Dolibarr URL with the submitted key, so the change cannot
     * point the server at an instance where nobody can sign in.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(IdentityResolver $identities, Settings $settings): array
    {
        return [
            function (Validator $validator) use ($identities, $settings): void {
                if ($validator->errors()->isNotEmpty() || ! $this->changesDolibarrUrl($settings)) {
                    return;
                }

                try {
                    $identity = $identities->resolve($this->apiKey(), $this->dolibarrUrl(), fresh: true);
                } catch (InvalidApiKeyException) {
                    $validator->errors()->add('api_key', __('Dolibarr rejects this API key.'));

                    return;
                } catch (IdentityForbiddenException) {
                    $validator->errors()->add('api_key', __('Dolibarr accepts this API key, but its user may not read their own user record.'));

                    return;
                } catch (DolibarrApiException $exception) {
                    $validator->errors()->add('dolibarr_url', $this->unreachableMessage($exception));

                    return;
                }

                if (! $identity->admin) {
                    $validator->errors()->add('api_key', __('This key does not belong to an administrator of this Dolibarr.'));

                    return;
                }

                $this->identity = $identity;
            },
        ];
    }

    /**
     * The submitted API key, empty when the URL does not change.
     */
    public function apiKey(): string
    {
        return $this->string('api_key')->toString();
    }

    /**
     * Owner of the submitted key on the new instance, or null when the
     * Dolibarr URL does not change.
     */
    public function newInstanceIdentity(): ?DolibarrIdentity
    {
        return $this->identity;
    }

    /**
     * Setting values to store, by setting key.
     *
     * A null database section clears every database setting. Otherwise
     * unset fields are cleared, except the password, which only changes
     * when the field is sent.
     *
     * @return array<string, string|null>
     */
    public function settings(): array
    {
        $db = $this->validated('db');
        $timezone = $this->validated('timezone');
        $values = [
            Settings::DOLIBARR_URL => $this->dolibarrUrl(),
            Settings::DOLIBARR_TIMEZONE => is_string($timezone) ? $timezone : null,
        ];

        foreach (self::DB_FIELDS as $field => $key) {
            $value = is_array($db) ? ($db[$field] ?? null) : null;
            $values[$key] = $value === null || $value === '' ? null : (string) $value;
        }

        if (is_array($db) && ! array_key_exists('password', $db)) {
            unset($values[Settings::DB_PASSWORD]);
        }

        return $values;
    }

    /**
     * Whether the submitted URL differs from the stored one.
     */
    protected function changesDolibarrUrl(Settings $settings): bool
    {
        return $this->dolibarrUrl() !== $settings->dolibarrUrl();
    }

    /**
     * Whether a stored database password would go to another host or port.
     */
    protected function movesDatabase(Settings $settings): bool
    {
        $db = $this->input('db');

        if (! is_array($db) || $settings->get(Settings::DB_PASSWORD) === null) {
            return false;
        }

        $host = is_scalar($db['host'] ?? null) ? trim((string) $db['host']) : '';
        $port = is_scalar($db['port'] ?? null) ? trim((string) $db['port']) : '';

        return $host !== (string) $settings->get(Settings::DB_HOST)
            || $port !== (string) $settings->get(Settings::DB_PORT);
    }
}
