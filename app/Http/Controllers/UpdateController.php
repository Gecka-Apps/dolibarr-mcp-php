<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers;

use App\Support\Release\UpdateCheck;
use App\Support\Release\UpdateFailedException;
use App\Support\Release\Updater;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Installed version, latest release and the update of the server to it,
 * driven step after step by the administration interface.
 *
 * Every answer carries the same report, so the interface renders whatever
 * call it made last. Only show() and check() may ask the release source
 * for its latest release; the other calls read the cached lookup.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class UpdateController extends Controller
{
    /**
     * The report, after a lookup of the latest release when none is cached.
     */
    public function show(Updater $updater, UpdateCheck $check): JsonResponse
    {
        $lookup = in_array(Updater::NO_HTTPS, $updater->blockers(), true) ? $check->cached() : $check->latest();

        return $this->report($updater, $lookup);
    }

    /**
     * Look the latest release up again, whatever the cache holds.
     */
    public function check(Updater $updater, UpdateCheck $check): JsonResponse
    {
        if (in_array(Updater::NO_HTTPS, $updater->blockers(), true)) {
            return $this->refusal(__('PHP on this server cannot open HTTPS connections.'));
        }

        return $this->report($updater, $check->check());
    }

    /**
     * Start the update to the latest release, or join the one under way.
     */
    public function start(Updater $updater, UpdateCheck $check): JsonResponse
    {
        if ($updater->blockers() !== []) {
            return $this->refusal(__('This installation cannot update itself.'));
        }

        $release = $check->release();

        if ($release === null) {
            return $this->refusal(__('No release is known. Check for updates first.'));
        }

        try {
            $state = $updater->start($release);
        } catch (UpdateFailedException $e) {
            return $this->refusal($e->translated());
        }

        return $this->report($updater, $check->cached(), $state);
    }

    /**
     * Carry the update under way on for one step.
     */
    public function step(Updater $updater, UpdateCheck $check): JsonResponse
    {
        [$state, $busy] = $updater->step();

        return $this->report($updater, $check->cached(), $state, $busy);
    }

    /**
     * The report the interface renders.
     *
     * @param  array{release: array{version: string, notes_url: string, published_at: ?string}|null, error: string|null, checked_at: int}|null  $lookup
     * @param  array<string, mixed>|null|false  $state  the update, false to read it
     */
    protected function report(Updater $updater, ?array $lookup, array|false|null $state = false, bool $busy = false): JsonResponse
    {
        $installed = $updater->installed();
        $release = $lookup['release'] ?? null;

        return response()->json(['data' => [
            'installed' => $installed,
            'latest' => $release === null ? null : [
                'version' => $release['version'],
                'notes_url' => $release['notes_url'],
                'published_at' => $release['published_at'],
            ],
            'checked_at' => $lookup === null ? null : date(DATE_ATOM, $lookup['checked_at']),
            'check_error' => $lookup['error'] ?? null,
            'update_available' => $release !== null && version_compare($release['version'], $installed, '>'),
            'blockers' => $updater->blockers(),
            'verifiable_with' => $updater->verifiableWith(),
            'update' => $this->progress($state === false ? $updater->state() : $state, $busy),
            'last_update' => $updater->lastUpdate(),
        ]]);
    }

    /**
     * What the interface shows of an update.
     *
     * @param  array<string, mixed>|null  $state
     * @return array<string, mixed>|null
     */
    protected function progress(?array $state, bool $busy): ?array
    {
        if ($state === null) {
            return null;
        }

        $error = $state['error'] ?? null;

        return [
            'version' => $state['version'],
            'from' => $state['from'],
            'phase' => $state['phase'],
            'progress' => match ($state['phase']) {
                Updater::DOWNLOAD => ['done' => $state['downloaded'], 'total' => $state['release']['archive']['size']],
                Updater::EXTRACT => ['done' => $state['next'], 'total' => $state['entries']],
                default => null,
            },
            'verified_by' => $state['verified_by'] ?? [],
            'error' => is_array($error) ? (new UpdateFailedException($error['message'], $error['replace']))->translated() : null,
            'busy' => $busy,
        ];
    }

    /**
     * An action refused, with the reason.
     */
    protected function refusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
