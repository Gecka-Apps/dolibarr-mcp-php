<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deletes dead OAuth records once a day, after the response of a request
 * to an OAuth endpoint has been sent. The server runs without a scheduler,
 * so there is no passport:purge.
 *
 * Revoked or expired refresh tokens and authorization codes go first. An
 * access token goes once it is revoked or expired and no live refresh
 * token points to it: refresh tokens are deleted with their access token,
 * and they are the only link from a refresh token to its client. A client
 * goes once it has neither tokens nor codes left and was registered more
 * than a day ago, which leaves time to complete a first authorization.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class PruneOAuthRecords
{
    /**
     * Cache key holding the time of the last run.
     */
    protected const CACHE_KEY = 'oauth.pruned';

    /**
     * Create the middleware.
     */
    public function __construct(protected Cache $cache) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    /**
     * Prune, unless another request did it in the last day.
     */
    public function terminate(Request $request, Response $response): void
    {
        if ($this->cache->add(self::CACHE_KEY, Date::now()->getTimestamp(), Date::now()->addDay())) {
            $this->prune();
        }
    }

    /**
     * Delete the dead records.
     */
    protected function prune(): void
    {
        $now = Date::now();
        $dead = fn($query) => $query->where('revoked', true)->orWhere('expires_at', '<', $now);

        Passport::refreshToken()->newQuery()->where($dead)->delete();
        Passport::authCode()->newQuery()->where($dead)->delete();

        $refreshTokens = Passport::refreshToken()->getTable();
        $accessTokens = Passport::token()->getTable();

        Passport::token()->newQuery()
            ->where($dead)
            ->whereNotExists(fn(Builder $query) => $query->from($refreshTokens)
                ->whereColumn("{$refreshTokens}.access_token_id", "{$accessTokens}.id"))
            ->delete();

        Passport::client()->newQuery()
            ->whereNull('owner_id')
            ->where('created_at', '<', $now->copy()->subDay())
            ->doesntHave('tokens')
            ->doesntHave('authCodes')
            ->delete();
    }
}
