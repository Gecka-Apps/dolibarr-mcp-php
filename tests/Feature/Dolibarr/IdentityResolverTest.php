<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Support\Settings;
use Illuminate\Cache\Events\CacheEvent;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

const IDENTITY_URL = 'https://erp.example.test/api/index.php';
const IDENTITY_KEY = 'secret-identity-key-abcdef0123456789';

/**
 * Trimmed GET users/info?includepermissions=1 answer of Dolibarr 22.
 *
 * @return array<string, mixed>
 */
function usersInfo(array $overrides = []): array
{
    return array_replace([
        'id' => '7',
        'entity' => '1',
        'login' => 'jdupont',
        'lastname' => 'Dupont',
        'firstname' => 'Jeanne',
        'email' => 'jeanne@example.test',
        'admin' => '0',
        'statut' => '1',
        'status' => '1',
        'rights' => [
            'user' => ['self' => ['creer' => 1, 'password' => 1], 'user' => ['lire' => '0']],
            'facture' => ['lire' => 1, 'creer' => '1', 'paiement' => '0', 'invoice_advance' => ['validate' => 1, 'send' => null]],
            'societe' => ['lire' => true, 'client' => ['voir' => '1'], 'contact' => ['lire' => 1, 'creer' => 0]],
            'produit' => [],
            'agenda' => ['myactions' => ['read' => 1]],
        ],
        'user_group_list' => [],
    ], $overrides);
}

beforeEach(function () {
    Http::preventStrayRequests();
    app(Settings::class)->set(Settings::DOLIBARR_URL, IDENTITY_URL);
});

it('turns users/info into an identity with dotted rights', function () {
    Http::fake([IDENTITY_URL . '/users/info*' => Http::response(usersInfo())]);

    $identity = app(IdentityResolver::class)->resolve(IDENTITY_KEY);

    expect($identity->id)->toBe(7)
        ->and($identity->login)->toBe('jdupont')
        ->and($identity->name)->toBe('Jeanne Dupont')
        ->and($identity->email)->toBe('jeanne@example.test')
        ->and($identity->admin)->toBeFalse()
        ->and($identity->rights)->toBe([
            'agenda.myactions.read',
            'facture.creer',
            'facture.invoice_advance.validate',
            'facture.lire',
            'societe.client.voir',
            'societe.contact.lire',
            'societe.lire',
            'user.self.creer',
            'user.self.password',
        ])
        ->and($identity->hasRight('facture.paiement'))->toBeFalse();

    Http::assertSent(fn(Request $request) => $request->url() === IDENTITY_URL . '/users/info?includepermissions=1'
        && $request->header('DOLAPIKEY') === [IDENTITY_KEY]);
});

it('reads the admin flag and tolerates missing names and email', function () {
    Http::fake(['*' => Http::response(usersInfo(['admin' => 1, 'firstname' => null, 'lastname' => '', 'email' => '', 'rights' => null]))]);

    $identity = app(IdentityResolver::class)->resolve(IDENTITY_KEY);

    expect($identity->admin)->toBeTrue()
        ->and($identity->name)->toBeNull()
        ->and($identity->email)->toBeNull()
        ->and($identity->rights)->toBe([]);
});

it('resolves against the given base URL', function () {
    Http::fake(['https://staging.example.test/*' => Http::response(usersInfo())]);

    app(IdentityResolver::class)->resolve(IDENTITY_KEY, 'https://staging.example.test/api/index.php');

    Http::assertSent(fn(Request $request) => str_starts_with($request->url(), 'https://staging.example.test/api/index.php/users/info'));
});

it('rejects a key Dolibarr does not accept', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 401, 'message' => 'Error user not valid']], 401)]);

    try {
        app(IdentityResolver::class)->resolve(IDENTITY_KEY);
        $this->fail('No exception was thrown.');
    } catch (InvalidApiKeyException $e) {
        expect($e->status)->toBe(401)
            ->and($e->getMessage())->toContain('Error user not valid')
            ->and($e->getMessage())->not->toContain(IDENTITY_KEY);
    }
});

it('tells a refused users/info apart from a rejected key', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 403, 'message' => 'Forbidden: Not allowed']], 403)]);

    try {
        app(IdentityResolver::class)->resolve(IDENTITY_KEY);
        $this->fail('No exception was thrown.');
    } catch (IdentityForbiddenException $e) {
        expect($e)->not->toBeInstanceOf(InvalidApiKeyException::class)
            ->and($e->status)->toBe(403)
            ->and($e->getMessage())->toContain('accepts the API key')
            ->toContain('user.self.creer')
            ->toContain('user.user.lire')
            ->toContain('Forbidden: Not allowed')
            ->not->toContain(IDENTITY_KEY);
    }
});

it('rejects a disabled user', function () {
    Http::fake(['*' => Http::response(usersInfo(['statut' => '0', 'status' => '0']))]);

    expect(fn() => app(IdentityResolver::class)->resolve(IDENTITY_KEY))
        ->toThrow(InvalidApiKeyException::class, 'disabled');
});

it('keeps other failures as API errors', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 500, 'message' => 'Database error']], 500)]);

    try {
        app(IdentityResolver::class)->resolve(IDENTITY_KEY);
        $this->fail('No exception was thrown.');
    } catch (DolibarrApiException $e) {
        expect($e)->not->toBeInstanceOf(InvalidApiKeyException::class)
            ->and($e->status)->toBe(500);
    }
});

it('refuses an answer that is not a Dolibarr user', function () {
    Http::fake(['*' => Http::response(['success' => ['code' => 200]])]);

    expect(fn() => app(IdentityResolver::class)->resolve(IDENTITY_KEY))
        ->toThrow(DolibarrApiException::class, 'unexpected payload');
});

it('refuses an answer that is not JSON', function () {
    Http::fake(['*' => Http::response('<html><body>Welcome</body></html>', 200, ['Content-Type' => 'text/html'])]);

    expect(fn() => app(IdentityResolver::class)->resolve(IDENTITY_KEY))
        ->toThrow(DolibarrApiException::class, 'not JSON');
});

it('caches identities for the configured time', function () {
    Http::fake(['*' => Http::response(usersInfo())]);
    $resolver = app(IdentityResolver::class);

    $resolver->resolve(IDENTITY_KEY);
    $resolver->resolve(IDENTITY_KEY);
    Http::assertSentCount(1);

    $this->travel(61)->seconds();
    $resolver->resolve(IDENTITY_KEY);
    Http::assertSentCount(2);
});

it('bypasses the cache when asked for a fresh answer', function () {
    Http::fake(['*' => Http::sequence()
        ->push(usersInfo())
        ->push(usersInfo(['email' => 'new@example.test']))]);
    $resolver = app(IdentityResolver::class);

    $resolver->resolve(IDENTITY_KEY);

    expect($resolver->resolve(IDENTITY_KEY, fresh: true)->email)->toBe('new@example.test')
        ->and($resolver->resolve(IDENTITY_KEY)->email)->toBe('new@example.test');
    Http::assertSentCount(2);
});

it('forgets a cached identity', function () {
    Http::fake(['*' => Http::response(usersInfo())]);
    $resolver = app(IdentityResolver::class);

    $resolver->resolve(IDENTITY_KEY);
    $resolver->forget(IDENTITY_KEY);
    $resolver->resolve(IDENTITY_KEY);

    Http::assertSentCount(2);
});

it('caches per key and per instance', function () {
    Http::fake(['*' => Http::response(usersInfo())]);
    $resolver = app(IdentityResolver::class);

    $resolver->resolve(IDENTITY_KEY);
    $resolver->resolve('another-key');
    $resolver->resolve(IDENTITY_KEY, 'https://staging.example.test/api/index.php');

    Http::assertSentCount(3);
});

it('never uses the raw key in a cache key', function () {
    Http::fake(['*' => Http::response(usersInfo())]);
    $keys = [];
    Event::listen('Illuminate\Cache\Events\*', function (string $name, array $payload) use (&$keys) {
        if ($payload[0] instanceof CacheEvent) {
            $keys[] = $payload[0]->key;
        }
    });
    $written = null;
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$written) {
        $written = $event;
    });

    app(IdentityResolver::class)->resolve(IDENTITY_KEY);
    app(IdentityResolver::class)->forget(IDENTITY_KEY);

    expect($keys)->not->toBeEmpty()
        ->and(implode("\n", $keys))->not->toContain(IDENTITY_KEY)
        ->and($written->key)->toBe('dolibarr.identity.' . hash('sha256', IDENTITY_URL . "\n" . IDENTITY_KEY))
        ->and($written->seconds)->toBe(60)
        ->and(serialize($written->value))->not->toContain(IDENTITY_KEY);
});
