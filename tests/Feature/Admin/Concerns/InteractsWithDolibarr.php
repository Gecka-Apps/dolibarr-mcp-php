<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature\Admin\Concerns;

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Http\Middleware\RefreshDolibarrIdentity;
use App\Models\User;
use App\Support\InstallCode;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\MockInterface;
use Throwable;

/**
 * Fakes of the Dolibarr layer for the administration API tests.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait InteractsWithDolibarr
{
    protected string $dolibarrUrl = 'https://erp.example.com/api/index.php';

    /**
     * Mark the server as installed against the test instance.
     */
    protected function installServer(): void
    {
        app(Settings::class)->set(Settings::DOLIBARR_URL, $this->dolibarrUrl);
    }

    /**
     * Act as the user, their identity counted as checked against Dolibarr
     * moments ago.
     */
    protected function signIn(User $user): static
    {
        Cache::put(RefreshDolibarrIdentity::cacheKey($user), true, RefreshDolibarrIdentity::INTERVAL);

        return $this->actingAs($user);
    }

    /**
     * Keep the installation code in a file of the test run, and hand the
     * code manager back.
     */
    protected function useInstallCode(): InstallCode
    {
        $directory = storage_path('framework/testing');
        File::ensureDirectoryExists($directory);

        $code = new InstallCode($directory . '/install-code-' . Str::random(8) . '.txt');
        $this->app->instance(InstallCode::class, $code);
        $this->beforeApplicationDestroyed(fn() => $code->forget());

        return $code;
    }

    /**
     * Contents of the installation code file.
     */
    protected function installCodeOf(InstallCode $code): string
    {
        return trim((string) file_get_contents($code->path()));
    }

    /**
     * A Dolibarr identity.
     */
    protected function identity(int $id = 1, string $login = 'admin', bool $admin = true): DolibarrIdentity
    {
        return new DolibarrIdentity(
            id: $id,
            login: $login,
            name: ucfirst($login) . ' User',
            email: $login . '@example.com',
            admin: $admin,
            rights: [],
        );
    }

    /**
     * Expect one fresh resolution of the key, answering with an identity
     * or failing with an exception.
     */
    protected function expectResolve(string $apiKey, ?string $baseUrl, DolibarrIdentity|Throwable $result): void
    {
        $this->mock(IdentityResolver::class, function (MockInterface $mock) use ($apiKey, $baseUrl, $result): void {
            $expectation = $mock->shouldReceive('resolve')->once()->with($apiKey, $baseUrl, true);

            $result instanceof Throwable ? $expectation->andThrow($result) : $expectation->andReturn($result);
        });
    }

    /**
     * Forbid any call to the identity resolver.
     */
    protected function forbidResolve(): void
    {
        $this->mock(IdentityResolver::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('resolve');
        });
    }

    /**
     * Bind a client mock returned for the given user, and hand it back for
     * expectations.
     */
    protected function clientFor(User $user): MockInterface
    {
        $client = Mockery::mock(DolibarrClient::class);

        $this->mock(DolibarrClientFactory::class, function (MockInterface $mock) use ($user, $client): void {
            $mock->shouldReceive('forUser')
                ->with(Mockery::on(fn(User $given): bool => $given->is($user)))
                ->andReturn($client);
        });

        return $client;
    }

    /**
     * Assert that none of the secrets appears anywhere in the response.
     */
    protected function assertNoSecrets(TestResponse $response, string ...$secrets): void
    {
        $content = (string) $response->getContent();

        foreach ($secrets as $secret) {
            expect($content)->not->toContain($secret);
        }

        expect($content)->not->toContain('api_key_hash');
    }
}
