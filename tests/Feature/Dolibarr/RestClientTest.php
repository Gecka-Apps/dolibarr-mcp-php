<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\RestClient;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

const REST_BASE_URL = 'https://erp.example.test/api/index.php';
const REST_API_KEY = 'k3y-that-must-never-leak-0123456789';

function restClient(int $retries = 0): RestClient
{
    return new RestClient(app(HttpFactory::class), REST_BASE_URL . '/', REST_API_KEY, retries: $retries, retryDelay: 10);
}

function apiFailure(callable $call): DolibarrApiException
{
    try {
        $call();
    } catch (DolibarrApiException $e) {
        expect($e->getMessage())->not->toContain(REST_API_KEY);

        return $e;
    }

    throw new RuntimeException('No DolibarrApiException was thrown.');
}

beforeEach(function () {
    Http::preventStrayRequests();
    Sleep::fake();
});

it('sends GET requests with the key, JSON headers and the query without nulls', function () {
    Http::fake(['*' => Http::response([['id' => '1', 'ref' => 'FA9901-0001']])]);

    $result = restClient()->get('/invoices', ['limit' => 10, 'sortfield' => null, 'thirdparty_ids' => '12']);

    expect($result)->toBe([['id' => '1', 'ref' => 'FA9901-0001']]);

    Http::assertSent(fn(Request $request) => $request->method() === 'GET'
        && $request->url() === REST_BASE_URL . '/invoices?limit=10&thirdparty_ids=12'
        && $request->header('DOLAPIKEY') === [REST_API_KEY]
        && $request->header('Accept') === ['application/json']);
});

it('sends POST and PUT payloads as JSON', function () {
    Http::fake(['*' => Http::response('42')]);

    expect(restClient()->post('invoices', ['socid' => 12, 'lines' => [['qty' => 1]]]))->toBe(42)
        ->and(restClient()->put('invoices/42', ['note_public' => 'Hello']))->toBe(42);

    Http::assertSent(fn(Request $request) => $request->method() === 'POST'
        && $request->url() === REST_BASE_URL . '/invoices'
        && $request->isJson()
        && $request->data() === ['socid' => 12, 'lines' => [['qty' => 1]]]);

    Http::assertSent(fn(Request $request) => $request->method() === 'PUT'
        && $request->url() === REST_BASE_URL . '/invoices/42'
        && $request->data() === ['note_public' => 'Hello']);
});

it('sends no body for an empty payload', function () {
    Http::fake(['*' => Http::response(['id' => 42])]);

    restClient()->post('invoices/42/validate');

    Http::assertSent(fn(Request $request) => $request->body() === '');
});

it('sends DELETE requests', function () {
    Http::fake(['*' => Http::response(['success' => ['code' => 200, 'message' => 'Invoice deleted']])]);

    expect(restClient()->delete('invoices/42'))->toBe(['success' => ['code' => 200, 'message' => 'Invoice deleted']]);

    Http::assertSent(fn(Request $request) => $request->method() === 'DELETE' && $request->url() === REST_BASE_URL . '/invoices/42');
});

it('decodes an empty body to an empty array', function () {
    Http::fake(['*' => Http::response('', 200)]);

    expect(restClient()->get('status'))->toBe([]);
});

it('refuses a successful answer that is not JSON', function () {
    Http::fake(['*' => Http::response('<html>Login</html>', 200, ['Content-Type' => 'text/html; charset=UTF-8'])]);

    $e = apiFailure(fn() => restClient()->get('status'));

    expect($e->status)->toBe(200)
        ->and($e->getMessage())->toBe('Dolibarr answered GET status with a body that is not JSON (text/html; charset=UTF-8): the URL does not lead to the Dolibarr REST API, or a proxy answered in its place.');
});

it('does not follow a redirect, so the key stays with the configured host', function () {
    Http::fake([
        'erp.example.test/*' => Http::response('', 301, ['Location' => 'http://elsewhere.example.test/api/index.php/status']),
        'elsewhere.example.test/*' => Http::response(['id' => 1]),
    ]);

    $e = apiFailure(fn() => restClient()->get('status'));

    expect($e->status)->toBe(301)
        ->and($e->getMessage())->toBe('The Dolibarr URL redirects (HTTP 301) to http://elsewhere.example.test/api/index.php/status. Configure the final API URL instead.');

    Http::assertSentCount(1);
    Http::assertNotSent(fn(Request $request) => str_contains($request->url(), 'elsewhere.example.test'));
});

it('reports a write Dolibarr answers with 304 as changing nothing, not as a redirect', function () {
    Http::fake(['*' => Http::response('', 304)]);

    $failure = apiFailure(fn() => restClient()->put('invoices/5/lines/9', ['qty' => 2]));

    expect($failure->status)->toBe(304)
        ->and($failure->getMessage())->toBe('Dolibarr changed nothing on PUT invoices/5/lines/9 (HTTP 304).');
});

it('reports a redirect without a target', function () {
    Http::fake(['*' => Http::response('', 302)]);

    expect(apiFailure(fn() => restClient()->post('invoices', ['socid' => 1]))->getMessage())
        ->toBe('The Dolibarr URL redirects (HTTP 302) without giving a target. Configure the final API URL instead.');
});

it('reads a list endpoint', function () {
    Http::fake(['*' => Http::response([['id' => '12']])]);

    expect(restClient()->list('thirdparties', ['limit' => 5]))->toBe([['id' => '12']]);

    Http::assertSent(fn(Request $request) => $request->method() === 'GET'
        && $request->url() === REST_BASE_URL . '/thirdparties?limit=5');
});

it('reads the 404 of a list endpoint as an empty list', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 404, 'message' => 'Not Found: No third parties found']], 404)]);

    expect(restClient()->list('thirdparties', ['sqlfilters' => "(t.nom:like:'nomatch%')"]))->toBe([]);
});

it('reads a list answer that is not an array as an empty list', function () {
    Http::fake(['*' => Http::response('null')]);

    expect(restClient()->list('invoices'))->toBe([]);
});

it('keeps the other failures of a list endpoint', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 403, 'message' => 'Forbidden: Access denied']], 403)]);

    expect(apiFailure(fn() => restClient()->list('thirdparties'))->status)->toBe(403);
});

it('uses the message of a Dolibarr error body', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 404, 'message' => 'Not Found: No invoice found']], 404)]);

    $e = apiFailure(fn() => restClient()->get('invoices/999'));

    expect($e->status)->toBe(404)
        ->and($e->getMessage())->toBe('Not Found: No invoice found');
});

it('falls back to a top-level message or error string', function () {
    Http::fakeSequence()
        ->push(['message' => 'Bad ref'], 422)
        ->push(['error' => 'Denied'], 403);

    expect(apiFailure(fn() => restClient()->get('x'))->getMessage())->toBe('Bad ref')
        ->and(apiFailure(fn() => restClient()->get('x'))->getMessage())->toBe('Denied');
});

it('describes errors that carry no message', function (int $status, string $message) {
    Http::fake(['*' => Http::response('<html>oops</html>', $status)]);

    $e = apiFailure(fn() => restClient()->post('invoices', ['socid' => 1]));

    expect($e->status)->toBe($status)
        ->and($e->getMessage())->toBe($message);
})->with([
    'validation' => [400, 'Validation failed'],
    'forbidden' => [403, 'HTTP 403: Forbidden'],
    'server error' => [500, 'An unexpected error occurred while processing invoices'],
]);

it('maps a connection failure to status 0', function () {
    Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect')]);

    $e = apiFailure(fn() => restClient()->get('status'));

    expect($e->status)->toBe(0)
        ->and($e->getMessage())->toContain('Dolibarr cannot be reached')
        ->and($e->reason)->toBe('cURL error 7: Failed to connect');
});

it('gives the message of the server as the reason', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 503, 'message' => 'Bad value for the API key. An API key should not start with dolcrypt:']], 503)]);

    $e = apiFailure(fn() => restClient()->get('users/info'));

    expect($e->status)->toBe(503)
        ->and($e->reason)->toBe('Bad value for the API key. An API key should not start with dolcrypt:');
});

it('reads an error body made of a bare line of text as the message', function () {
    Http::fake(['*' => Http::response("API not found (failed to include API file)\n", 501, ['Content-Type' => 'text/html; charset=UTF-8'])]);

    $e = apiFailure(fn() => restClient()->get('users/info'));

    expect($e->status)->toBe(501)
        ->and($e->getMessage())->toBe('API not found (failed to include API file)')
        ->and($e->reason)->toBe('API not found (failed to include API file)');
});

it('gives no reason when the status is all there is', function (int $status) {
    Http::fake(['*' => Http::response('<html>oops</html>', $status)]);

    expect(apiFailure(fn() => restClient()->get('users/info'))->reason)->toBeNull();
})->with([400, 403, 500, 503]);

it('gives the target of a redirect and the type of a body that is not JSON as reasons', function () {
    Http::fakeSequence()
        ->push('', 301, ['Location' => 'https://www.erp.example.test/api/index.php/status'])
        ->push('', 302)
        ->push('<html>Login</html>', 200, ['Content-Type' => 'text/html']);

    expect(apiFailure(fn() => restClient()->get('status'))->reason)
        ->toBe('it redirects to https://www.erp.example.test/api/index.php/status. Enter the final address instead.')
        ->and(apiFailure(fn() => restClient()->get('status'))->reason)
        ->toBe('it redirects without giving a target. Enter the final address instead.')
        ->and(apiFailure(fn() => restClient()->get('status'))->reason)
        ->toBe('the answer is not JSON (text/html), so the address does not lead to the Dolibarr REST API, or a proxy answers in its place.');
});

it('masks the key wherever the server echoes it', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message . json_encode($event->context);
    });

    Http::fakeSequence()
        ->push(['error' => ['message' => 'Unknown key ' . REST_API_KEY]], 500)
        ->push('', 302, ['Location' => 'https://evil.example.test/?k=' . urlencode(REST_API_KEY)]);

    $error = apiFailure(fn() => restClient()->post('invoices', ['socid' => 1]));
    $redirect = apiFailure(fn() => restClient()->post('invoices', ['socid' => 1]));

    expect($error->getMessage())->toBe('Unknown key [API key]')
        ->and($error->reason)->toBe('Unknown key [API key]')
        ->and($redirect->getMessage())->not->toContain(urlencode(REST_API_KEY))
        ->and($redirect->reason)->toContain('https://evil.example.test/?k=[API key]')
        ->and(implode("\n", $logged))->not->toContain(REST_API_KEY)
        ->and(implode("\n", $logged))->toContain('[API key]');
});

it('reduces the reason to one line of plain text of bounded length', function () {
    Http::fake(['*' => Http::response(['message' => "<b>Access</b>\n\tdenied\x07 " . str_repeat('x', 1000)], 403)]);

    $reason = apiFailure(fn() => restClient()->get('status'))->reason;

    expect($reason)->toStartWith('Access denied x')
        ->and(mb_strlen((string) $reason))->toBeLessThanOrEqual(303)
        ->and($reason)->not->toContain('<b>')
        ->and($reason)->not->toMatch('/[\x00-\x1F\x7F]/');
});

it('retries a GET answered with a gateway error', function () {
    Http::fakeSequence()
        ->push('', 503)
        ->push(['id' => 1], 200);

    expect(restClient(retries: 2)->get('invoices/1'))->toBe(['id' => 1]);

    Http::assertSentCount(2);
});

it('gives up after the configured retries', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 502, 'message' => 'Bad Gateway']], 502)]);

    expect(apiFailure(fn() => restClient(retries: 2)->get('invoices'))->status)->toBe(502);

    Http::assertSentCount(3);
});

it('does not retry a POST', function () {
    Http::fake(['*' => Http::response('', 503)]);

    expect(apiFailure(fn() => restClient(retries: 2)->post('invoices', ['socid' => 1]))->status)->toBe(503);

    Http::assertSentCount(1);
});

it('builds clients on the configured URL or on the given one', function () {
    app(Settings::class)->set(Settings::DOLIBARR_URL, REST_BASE_URL);
    Http::fake(['*' => Http::response([])]);

    app(DolibarrClientFactory::class)->forKey(REST_API_KEY)->get('status');
    app(DolibarrClientFactory::class)->forKey(REST_API_KEY, 'https://other.example.test/api')->get('status');

    Http::assertSent(fn(Request $request) => $request->url() === REST_BASE_URL . '/status');
    Http::assertSent(fn(Request $request) => $request->url() === 'https://other.example.test/api/status');
});

it('refuses to build a client before installation', function () {
    expect(fn() => app(DolibarrClientFactory::class)->forKey(REST_API_KEY))
        ->toThrow(DolibarrApiException::class, 'not installed');
});

it('builds a client with the key stored for a user', function () {
    app(Settings::class)->set(Settings::DOLIBARR_URL, REST_BASE_URL);
    Http::fake(['*' => Http::response([])]);
    $user = User::factory()->create(['api_key' => 'stored-user-key']);

    app(DolibarrClientFactory::class)->forUser($user)->get('status');

    Http::assertSent(fn(Request $request) => $request->header('DOLAPIKEY') === ['stored-user-key']);
});

it('refuses a user without a stored key', function () {
    app(Settings::class)->set(Settings::DOLIBARR_URL, REST_BASE_URL);
    $user = User::factory()->create(['api_key' => null]);

    expect(fn() => app(DolibarrClientFactory::class)->forUser($user))
        ->toThrow(DolibarrApiException::class, "No Dolibarr API key is stored for user {$user->login}.");
});
