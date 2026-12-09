<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers;

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Http\Resources\DolibarrUserResource;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * The users of the Dolibarr instance, to pick from when granting access.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class DolibarrUserController extends Controller
{
    /**
     * Every Dolibarr user, by login, flagged when a local record exists.
     */
    public function __invoke(DolibarrClientFactory $clients, #[CurrentUser] User $admin): AnonymousResourceCollection
    {
        try {
            // A zero limit makes Dolibarr return every row.
            $records = $clients->forUser($admin)->get('users', [
                'sortfield' => 't.login',
                'sortorder' => 'ASC',
                'limit' => 0,
            ]);
        } catch (DolibarrApiException) {
            abort(Response::HTTP_BAD_GATEWAY, __('Dolibarr cannot be queried.'));
        }

        $registered = User::query()->pluck('dolibarr_id')->flip();

        $resources = collect(is_array($records) ? $records : [])
            ->filter(fn(mixed $record): bool => is_array($record) || is_object($record))
            ->map(function (array|object $record) use ($registered): DolibarrUserResource {
                $id = DolibarrUserResource::fromDolibarr($record)['dolibarr_id'];

                return DolibarrUserResource::make($record)->registered($registered->has($id));
            })
            ->values();

        return DolibarrUserResource::collection($resources);
    }
}
