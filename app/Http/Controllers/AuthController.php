<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\SwitchAccountRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Session sign-in with a Dolibarr API key.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class AuthController extends Controller
{
    /**
     * Sign in the owner of the key.
     *
     * A Dolibarr administrator gets a local record on first sign-in; any
     * other user must have been registered by an administrator. Identity
     * fields, the admin flag and the key are copied from Dolibarr on every
     * sign-in.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $identity = $request->identity();
        $user = User::query()->firstWhere('dolibarr_id', $identity->id);

        if ($user === null) {
            abort_unless($identity->admin, Response::HTTP_FORBIDDEN, __('Your Dolibarr account has no access to this server.'));

            $user = new User([
                'dolibarr_id' => $identity->id,
                'can_use' => true,
                'can_write' => false,
                'can_delete' => false,
                'can_sql' => false,
                'can_accounting' => false,
            ]);
        }

        $user->fill([
            'login' => $identity->login,
            'name' => $identity->name,
            'email' => $identity->email,
            'is_admin' => $identity->admin,
            'api_key' => $request->apiKey(),
        ])->save();

        Auth::login($user);
        $request->session()->regenerate();

        // A record created on first sign-in would otherwise answer 201.
        return UserResource::make($user)->response()->setStatusCode(Response::HTTP_OK);
    }

    /**
     * End the session.
     */
    public function logout(Request $request): HttpResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    /**
     * End the session from the OAuth consent screen and send the browser to
     * the sign-in page, which resumes the authorization request once
     * another account has signed in.
     */
    public function switchAccount(SwitchAccountRequest $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('spa', ['any' => 'login', 'redirect' => $request->authorizationRequest()]);
    }

    /**
     * The signed-in user.
     */
    public function me(#[CurrentUser] User $user): UserResource
    {
        return UserResource::make($user);
    }
}
