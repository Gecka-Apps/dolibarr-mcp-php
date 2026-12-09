<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Providers;

use App\Support\Release\SchemaUpgrader;
use App\Support\Release\Site;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

/**
 * Settings that only apply to a site installed from a release zip.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class ReleaseServiceProvider extends ServiceProvider
{
    /**
     * Register the schema upgrader.
     */
    public function register(): void
    {
        $this->app->singleton(SchemaUpgrader::class, fn(): SchemaUpgrader => new SchemaUpgrader(
            $this->app->storagePath('framework/schema-version'),
            (string) config('app.version'),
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
