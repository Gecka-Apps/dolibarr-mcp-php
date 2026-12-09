<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Providers;

use App\Support\Release\ReleaseSignature;
use App\Support\Release\ReleaseSource;
use App\Support\Release\SchemaUpgrader;
use App\Support\Release\Site;
use App\Support\Release\UpdateCheck;
use App\Support\Release\Updater;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

/**
 * Settings that only apply to a site installed from a release zip, and
 * the services that update such a site from the administration page.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class ReleaseServiceProvider extends ServiceProvider
{
    /**
     * Register the schema upgrader and the update services.
     */
    public function register(): void
    {
        $this->app->singleton(SchemaUpgrader::class, fn(): SchemaUpgrader => new SchemaUpgrader(
            $this->app->storagePath('framework/schema-version'),
            (string) config('app.version'),
        ));

        // The keys shipped with the running release, never a configured path.
        $this->app->singleton(ReleaseSignature::class, fn(): ReleaseSignature => new ReleaseSignature(
            $this->app->path('Support/Release/keys'),
        ));

        $this->app->bind(ReleaseSource::class, fn(Application $app): ReleaseSource => new ReleaseSource(
            $app->make(HttpFactory::class),
            (string) config('updates.api_url'),
            (string) config('updates.repository'),
            ['User-Agent' => 'Dolibarr-MCP/' . config('app.version')],
        ));

        $this->app->bind(UpdateCheck::class, fn(Application $app): UpdateCheck => new UpdateCheck(
            $app->make(ReleaseSource::class),
            $app->make(CacheFactory::class)->store(),
            (int) config('updates.check_hours'),
            (int) config('updates.retry_minutes'),
        ));

        $this->app->bind(Updater::class, fn(Application $app): Updater => new Updater(
            Site::root(),
            $app->storagePath('app/update'),
            (string) config('app.version'),
            $app->make(ReleaseSignature::class),
            $app->make(ReleaseSource::class),
            (int) config('updates.step_seconds'),
        ));
    }

    /**
     * Point Vite at the manifest of this release and honour APP_URL.
     */
    public function boot(): void
    {
        if (! Site::deployed()) {
            return;
        }

        // public/build collects the assets of every release extracted on the
        // site; each release reads its own manifest.
        Vite::useManifestFilename('manifest-' . config('app.version') . '.json');

        $this->forceRootUrl();
    }

    /**
     * Generate every URL from APP_URL when it is set, for a site behind a
     * proxy or a load balancer that hides the public scheme or host. Left
     * empty, URLs follow the address of each request.
     */
    protected function forceRootUrl(): void
    {
        $url = rtrim((string) config('app.url'), '/');
        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return;
        }

        URL::forceRootUrl($url);
        URL::forceScheme($scheme);
    }
}
