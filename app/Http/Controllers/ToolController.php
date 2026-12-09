<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers;

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Http\Resources\ToolResource;
use App\Mcp\ToolCatalog;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP tools of the signed-in user.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class ToolController extends Controller
{
    /**
     * The tools the MCP server lists to the user.
     *
     * A user without the use permission is refused, as /mcp refuses them.
     * A stored key Dolibarr no longer accepts ends the session, as the
     * identity check of the interface does, and an unreachable Dolibarr
     * answers 502.
     */
    public function __invoke(Request $request, #[CurrentUser] User $user, ToolCatalog $catalog): AnonymousResourceCollection
    {
        abort_unless($user->can_use, Response::HTTP_FORBIDDEN, __('Your Dolibarr account has no access to this server.'));

        try {
            $context = $catalog->contextFor($user);
        } catch (InvalidApiKeyException|IdentityForbiddenException) {
            $this->endSession($request, __('Dolibarr no longer accepts your API key. Sign in again.'));
        } catch (DolibarrApiException) {
            abort(Response::HTTP_BAD_GATEWAY, __('Dolibarr cannot be reached.'));
        }

        return ToolResource::collection($catalog->listedFor($context, $request));
    }

    /**
     * Sign the user out and answer 401.
     */
    protected function endSession(Request $request, string $message): never
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        abort(Response::HTTP_UNAUTHORIZED, $message);
    }
}
