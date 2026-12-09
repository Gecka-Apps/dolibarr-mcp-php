<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Models\User;
use App\Support\Settings;
use Tests\Feature\Admin\Concerns\InteractsWithDolibarr;

uses(InteractsWithDolibarr::class);

beforeEach(function () {
    $this->installCode = $this->useInstallCode();
    $this->installCode->ensure();
    $this->code = $this->installCodeOf($this->installCode);
});

it('installs the server and signs the administrator in', function (string $submitted) {
    $this->expectResolve('admin-key', 'https://erp.example.com/api/index.php', $this->identity(7, 'admin'));

    $response = $this->postJson('/api/install', ['install_code' => $this->code, 'dolibarr_url' => $submitted, 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'])
        ->assertCreated()
        ->assertJsonPath('data.dolibarr_id', 7)
        ->assertJsonPath('data.login', 'admin')
        ->assertJsonPath('data.name', 'Admin User')
        ->assertJsonPath('data.email', 'admin@example.com')
        ->assertJsonPath('data.is_admin', true)
        ->assertJsonPath('data.can_use', true)
        ->assertJsonPath('data.can_write', false)
        ->assertJsonPath('data.can_delete', false)
        ->assertJsonPath('data.can_sql', false)
        ->assertJsonPath('data.can_accounting', false)
        ->assertJsonPath('data.has_api_key', true);

    expect(array_keys($response->json('data')))->toBe([
        'id', 'dolibarr_id', 'login', 'name', 'email', 'is_admin', 'can_use',
        'can_write', 'can_delete', 'can_sql', 'can_accounting', 'has_api_key', 'last_seen_at',
    ]);
    $this->assertNoSecrets($response, 'admin-key', $this->code);

    expect((new Settings())->dolibarrUrl())->toBe('https://erp.example.com/api/index.php')
        ->and((new Settings())->dolibarrTimezone())->toBe('Pacific/Noumea');

    $user = User::query()->sole();
    expect($user->api_key)->toBe('admin-key');
    $this->assertAuthenticatedAs($user);
})->with([
    'root URL' => 'https://erp.example.com',
    'root URL with trailing slash' => 'https://erp.example.com/',
    'API directory' => 'https://erp.example.com/api/',
    'API entry point' => 'https://erp.example.com/api/index.php',
    'API entry point with trailing slash' => 'https://erp.example.com/api/index.php/',
    'API explorer address with query' => 'https://erp.example.com/api/index.php?foo=bar',
]);

it('deletes the installation code once installed', function () {
    $this->expectResolve('admin-key', $this->dolibarrUrl, $this->identity());

    $this->postJson('/api/install', ['install_code' => $this->code, 'dolibarr_url' => 'https://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'])
        ->assertCreated();

    expect(is_file($this->installCode->path()))->toBeFalse();
});

it('accepts the code typed in lower case with spaces', function () {
    $this->expectResolve('admin-key', $this->dolibarrUrl, $this->identity());

    $typed = ' ' . strtolower(str_replace('-', ' ', $this->code)) . ' ';

    $this->postJson('/api/install', ['install_code' => $typed, 'dolibarr_url' => 'https://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'])
        ->assertCreated();
});

it('refuses a wrong installation code before contacting Dolibarr', function (string $code) {
    $this->forbidResolve();

    $this->postJson('/api/install', ['install_code' => $code, 'dolibarr_url' => 'https://internal.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('install_code')
        ->assertJsonMissingValidationErrors(['dolibarr_url', 'api_key']);

    expect((new Settings())->installed())->toBeFalse()
        ->and(User::query()->count())->toBe(0)
        ->and(is_file($this->installCode->path()))->toBeTrue();
    $this->assertGuest();
})->with([
    'wrong code' => 'AAAA-BBBB-CCCC-DDDD',
    'blank once normalised' => ' - ',
]);

it('creates a missing code file, which the request cannot match', function () {
    $this->forbidResolve();
    $this->installCode->forget();

    $this->postJson('/api/install', ['install_code' => $this->code, 'dolibarr_url' => 'https://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('install_code');

    expect(is_file($this->installCode->path()))->toBeTrue()
        ->and($this->installCodeOf($this->installCode))->not->toBe($this->code);
});

it('keeps the code file private and the first code of racing requests', function () {
    $this->installCode->forget();
    $this->installCode->ensure();
    $first = $this->installCodeOf($this->installCode);

    $this->installCode->ensure();

    expect($this->installCodeOf($this->installCode))->toBe($first)
        ->and($first)->toMatch('/^[A-Z2-9]{4}(-[A-Z2-9]{4}){3}$/')
        ->and(fileperms($this->installCode->path()) & 0777)->toBe(0600)
        ->and(glob(dirname($this->installCode->path()) . '/.' . basename($this->installCode->path()) . '.*.tmp'))->toBe([]);
});

it('keeps a Dolibarr installed in a sub-directory', function () {
    $this->expectResolve('admin-key', 'https://example.com/dolibarr/htdocs/api/index.php', $this->identity());

    $this->postJson('/api/install', ['install_code' => $this->code, 'dolibarr_url' => 'https://example.com/dolibarr/htdocs/', 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'])
        ->assertCreated();

    expect((new Settings())->dolibarrUrl())->toBe('https://example.com/dolibarr/htdocs/api/index.php');
});

it('refuses to install twice', function () {
    $this->installServer();
    $this->forbidResolve();

    $this->postJson('/api/install', ['install_code' => $this->code, 'dolibarr_url' => 'https://other.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'])
        ->assertStatus(409)
        ->assertJsonStructure(['message']);

    expect((new Settings())->dolibarrUrl())->toBe($this->dolibarrUrl);
});

it('validates the fields', function (array $payload, string $field) {
    $this->forbidResolve();

    $this->postJson('/api/install', $payload + ['install_code' => $this->code, 'timezone' => 'Pacific/Noumea'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect((new Settings())->dolibarrTimezone())->toBeNull();
})->with([
    'missing time zone' => [['dolibarr_url' => 'https://erp.example.com', 'api_key' => 'admin-key', 'timezone' => null], 'timezone'],
    'unknown time zone' => [['dolibarr_url' => 'https://erp.example.com', 'api_key' => 'admin-key', 'timezone' => 'Pacific/Atlantis'], 'timezone'],
    'offset instead of a zone' => [['dolibarr_url' => 'https://erp.example.com', 'api_key' => 'admin-key', 'timezone' => '+11:00'], 'timezone'],
    'missing code' => [['install_code' => null, 'dolibarr_url' => 'https://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'], 'install_code'],
    'missing URL' => [['api_key' => 'admin-key'], 'dolibarr_url'],
    'malformed URL' => [['dolibarr_url' => 'not a url', 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'], 'dolibarr_url'],
    'plain HTTP URL' => [['dolibarr_url' => 'http://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'], 'dolibarr_url'],
    'non HTTP URL' => [['dolibarr_url' => 'ftp://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'], 'dolibarr_url'],
    'missing key' => [['dolibarr_url' => 'https://erp.example.com'], 'api_key'],
]);

it('refuses an unknown time zone in French before contacting Dolibarr', function () {
    $this->forbidResolve();

    $this->withHeader('Accept-Language', 'fr')
        ->postJson('/api/install', ['install_code' => $this->code, 'dolibarr_url' => 'https://erp.example.com', 'timezone' => 'Noumea', 'api_key' => 'admin-key'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['timezone' => 'Le champ fuseau horaire doit être un fuseau horaire valide.'])
        ->assertJsonMissingValidationErrors(['dolibarr_url', 'api_key', 'install_code']);
});

it('reports a rejected key on the key field', function () {
    $this->expectResolve('bad-key', $this->dolibarrUrl, new InvalidApiKeyException('Unauthorized', 401));

    $this->postJson('/api/install', ['install_code' => $this->code, 'dolibarr_url' => 'https://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'bad-key'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('api_key')
        ->assertJsonMissingValidationErrors('dolibarr_url');

    expect((new Settings())->installed())->toBeFalse();
    expect(User::query()->count())->toBe(0);
});

it('reports an unreachable Dolibarr on the URL field', function (int $status) {
    $this->expectResolve('admin-key', $this->dolibarrUrl, new DolibarrApiException('cURL error 6 for admin-key', $status));

    $response = $this->postJson('/api/install', ['install_code' => $this->code, 'dolibarr_url' => 'https://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('dolibarr_url')
        ->assertJsonMissingValidationErrors('api_key');

    $this->assertNoSecrets($response, 'admin-key', $this->code);
    expect((new Settings())->installed())->toBeFalse();
})->with([
    'no answer' => 0,
    'not found' => 404,
]);

it('shows the reason Dolibarr gives with its status on the URL field', function (DolibarrApiException $exception, string $message) {
    $this->expectResolve('admin-key', $this->dolibarrUrl, $exception);

    $this->postJson('/api/install', ['install_code' => $this->code, 'dolibarr_url' => 'https://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['dolibarr_url' => $message])
        ->assertJsonMissingValidationErrors('api_key');
})->with([
    'message of the server' => [
        new DolibarrApiException('Forbidden by WAF', 503, 'Forbidden by WAF'),
        'Dolibarr answers with HTTP 503 at this URL: Forbidden by WAF',
    ],
    'no answer' => [
        new DolibarrApiException('Dolibarr cannot be reached: cURL error 6', 0, 'cURL error 6: Could not resolve host'),
        'Dolibarr cannot be reached at this URL: cURL error 6: Could not resolve host',
    ],
    'status only' => [
        new DolibarrApiException('HTTP 502: Bad Gateway', 502),
        'Dolibarr answers with HTTP 502 at this URL.',
    ],
]);

it('refuses the encrypted form of a key before contacting Dolibarr', function (string $key) {
    $this->forbidResolve();

    $this->withHeader('Accept-Language', 'fr')
        ->postJson('/api/install', ['install_code' => $this->code, 'dolibarr_url' => 'https://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => $key])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['api_key' => 'Ceci est la forme chiffrée sous laquelle Dolibarr enregistre la clé'])
        ->assertJsonMissingValidationErrors(['dolibarr_url', 'install_code']);

    expect((new Settings())->installed())->toBeFalse();
})->with('encrypted api keys');

it('refuses a key that does not belong to a Dolibarr administrator', function () {
    $this->expectResolve('user-key', $this->dolibarrUrl, $this->identity(3, 'jdoe', admin: false));

    $this->postJson('/api/install', ['install_code' => $this->code, 'dolibarr_url' => 'https://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'user-key'])
        ->assertForbidden()
        ->assertJsonStructure(['message']);

    expect((new Settings())->installed())->toBeFalse();
    expect(User::query()->count())->toBe(0);
    expect(is_file($this->installCode->path()))->toBeTrue();
    $this->assertGuest();
});

it('rate limits the installation attempts', function () {
    $this->forbidResolve();

    foreach (range(1, 10) as $attempt) {
        $this->postJson('/api/install', ['install_code' => 'AAAA-BBBB-CCCC-DDDD', 'dolibarr_url' => 'https://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'k'])
            ->assertUnprocessable();
    }

    $this->postJson('/api/install', ['install_code' => $this->code, 'dolibarr_url' => 'https://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'k'])
        ->assertTooManyRequests();
});
