<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Users;

use App\Dolibarr\Entities\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;

/**
 * Field selection of the user tools, limited to the fields the User
 * entity makes available.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait RestrictsUserFields
{
    /**
     * The "fields" argument, naming the fields a caller may ask for.
     */
    protected function userFieldsParameter(JsonSchema $schema): Type
    {
        return $schema->string()
            ->description('Comma-separated fields to return, among: ' . implode(', ', $this->userEntity()->available()) . '. Default: ' . implode(', ', User::IDENTITY) . '.');
    }

    /**
     * Refuse the requested fields outside the available ones, before any
     * call to Dolibarr.
     *
     * @param  list<string>|null  $fields
     *
     * @throws ValidationException
     */
    protected function refuseUnavailableUserFields(?array $fields): void
    {
        $refused = array_values(array_unique(array_diff($fields ?? [], $this->userEntity()->available())));

        if ($refused !== []) {
            throw ValidationException::withMessages([
                'fields' => 'Field(s) not available for users: ' . implode(', ', $refused) . '. Available: ' . implode(', ', $this->userEntity()->available()) . '.',
            ]);
        }
    }

    /**
     * Definition of the user entity.
     */
    protected function userEntity(): User
    {
        $entity = $this->entity('user');
        assert($entity instanceof User);

        return $entity;
    }
}
