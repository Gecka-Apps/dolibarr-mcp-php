<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers;

use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Local users and the permissions granted to them on the MCP server.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class UserController extends Controller
{
    /**
     * Every local user, by login.
     */
    public function index(): AnonymousResourceCollection
    {
        return UserResource::collection(User::query()->orderBy('login')->get());
    }

    /**
     * Grant access to a Dolibarr user before their first sign-in. The key
     * is stored when they sign in.
     */
    public function store(StoreUserRequest $request): UserResource
    {
        $record = $request->dolibarrUser();

        $user = User::query()->create([
            'dolibarr_id' => $record['dolibarr_id'],
            'login' => $record['login'],
            'name' => $record['name'],
            'email' => $record['email'],
            'is_admin' => $record['is_admin'],
            'can_use' => true,
            'can_write' => false,
            'can_delete' => false,
            'can_sql' => false,
            'can_accounting' => false,
        ]);

        // A freshly created model makes the resource answer 201.
        return UserResource::make($user);
    }

    /**
     * Change the permissions of a user.
     */
    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        $user->update($request->validated());

        return UserResource::make($user);
    }

    /**
     * Remove a user. Administrators cannot remove themselves, which keeps
     * at least one administrator able to sign in.
     */
    public function destroy(User $user, #[CurrentUser] User $admin): Response
    {
        if ($user->is($admin)) {
            throw ValidationException::withMessages([
                'user' => __('You cannot delete your own account.'),
            ]);
        }

        $user->delete();

        return response()->noContent();
    }
}
