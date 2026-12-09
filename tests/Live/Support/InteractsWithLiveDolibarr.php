<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Live\Support;

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Contracts\VersionResolver;
use App\Dolibarr\DolibarrDates;
use App\Mcp\McpContext;
use App\Mcp\Servers\DolibarrServer;
use App\Models\User;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Collator;
use Laravel\Mcp\Server\Testing\TestResponse;

/**
 * Runs MCP tools against a real Dolibarr, as the owner of an API key.
 *
 * The instance comes from DOLIBARR_LIVE_URL and DOLIBARR_LIVE_KEY; without
 * them every test is skipped. The key must belong to an administrator and
 * the instance must report itself as non-production, since write tools
 * create records there. DOLIBARR_LIVE_TIMEZONE is stored as the time zone
 * of the Dolibarr server, UTC when unset. DOLIBARR_LIVE_DB_HOST, _PORT,
 * _DATABASE, _USERNAME, _PASSWORD, _PREFIX and _ENTITY configure the direct
 * database access for the SQL tools, which are skipped without it.
 *
 * Calls go through a RecordingClient, so a test can check that an argument
 * was refused before any request reached Dolibarr. The request context
 * carries the version the instance reports.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait InteractsWithLiveDolibarr
{
    protected RecordingClient $dolibarr;

    /** Client outside the recording, for raw answers and clean-up. */
    protected DolibarrClient $raw;

    /** Answer of GET status. */
    protected array $status = [];

    /**
     * Connect to the live instance as the owner of the key, holding every
     * MCP permission, or skip the test.
     */
    protected function connectToLiveDolibarr(): void
    {
        $url = env('DOLIBARR_LIVE_URL');
        $key = env('DOLIBARR_LIVE_KEY');

        if (! is_string($url) || $url === '' || ! is_string($key) || $key === '') {
            $this->markTestSkipped('DOLIBARR_LIVE_URL and DOLIBARR_LIVE_KEY are not set.');
        }

        $this->raw = app(DolibarrClientFactory::class)->forKey($key, $url);
        $this->status = $this->raw->get('status')['success'] ?? [];

        if (($this->status['environment'] ?? null) !== 'non-production') {
            $this->markTestSkipped('The live suite runs only against a non-production Dolibarr, with an administrator key.');
        }

        $identity = app(IdentityResolver::class)->resolve($key, $url, fresh: true);
        $user = User::factory()->create([
            'dolibarr_id' => $identity->id,
            'login' => $identity->login,
            'api_key' => $key,
            'can_write' => true,
            'can_delete' => true,
            'can_sql' => true,
            'can_accounting' => true,
        ])->refresh();

        $this->dolibarr = new RecordingClient($this->raw);
        app()->instance(McpContext::class, new McpContext($user, $identity, $this->dolibarr, app(VersionResolver::class)->resolve($this->raw, $url)));

        $this->configureLiveSettings();
    }

    /**
     * Connect to the live instance to record fixtures, or skip the test
     * unless DOLIBARR_LIVE_RECORD is 1.
     */
    protected function connectToRecord(): void
    {
        if (env('DOLIBARR_LIVE_RECORD') !== '1') {
            $this->markTestSkipped('Set DOLIBARR_LIVE_RECORD=1 to record the fixtures.');
        }

        $this->connectToLiveDolibarr();
    }

    /**
     * Anonymize answers of the live instance and write them as the fixtures
     * of an entity, tests/Fixtures/Dolibarr/<entity>/<name>.json, along with
     * the version and time zone of the instance in meta.json.
     *
     * @param  array<string, mixed>  $answers  Raw answers by fixture name
     */
    protected function recordFixtures(string $entity, array $answers): void
    {
        $anonymizer = new FixtureAnonymizer();
        $fixtures = array_map(fn(mixed $answer): mixed => $anonymizer->anonymize($answer), $answers);
        $encode = fn(mixed $fixture): string => json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        $encoded = array_map($encode, $fixtures);

        expect($anonymizer->survivors())->toBe([], 'An original value survived the anonymization.');

        $root = base_path('tests/Fixtures/Dolibarr');
        is_dir("{$root}/{$entity}") || mkdir("{$root}/{$entity}", 0775, true);

        foreach ($encoded as $name => $json) {
            file_put_contents("{$root}/{$entity}/{$name}.json", $json);
        }

        file_put_contents("{$root}/meta.json", $encode([
            'dolibarr_version' => $this->status['dolibarr_version'] ?? null,
            'timezone' => $this->status['timestamp_php_tz'] ?? null,
        ]));
    }

    /**
     * Store the time zone and the direct database settings given in the
     * environment.
     */
    protected function configureLiveSettings(): void
    {
        $settings = app(Settings::class);
        $variables = [
            Settings::DOLIBARR_TIMEZONE => 'DOLIBARR_LIVE_TIMEZONE',
            Settings::DB_HOST => 'DOLIBARR_LIVE_DB_HOST',
            Settings::DB_PORT => 'DOLIBARR_LIVE_DB_PORT',
            Settings::DB_DATABASE => 'DOLIBARR_LIVE_DB_DATABASE',
            Settings::DB_USERNAME => 'DOLIBARR_LIVE_DB_USERNAME',
            Settings::DB_PASSWORD => 'DOLIBARR_LIVE_DB_PASSWORD',
            Settings::DB_PREFIX => 'DOLIBARR_LIVE_DB_PREFIX',
            Settings::DB_ENTITY => 'DOLIBARR_LIVE_DB_ENTITY',
        ];

        foreach ($variables as $setting => $variable) {
            $value = env($variable);

            if (is_scalar($value) && (string) $value !== '') {
                $settings->set($setting, (string) $value);
            }
        }
    }

    /**
     * Skip the test unless the direct database access is configured.
     */
    protected function requireLiveDatabase(): void
    {
        if (! app(Settings::class)->databaseConfigured()) {
            $this->markTestSkipped('DOLIBARR_LIVE_DB_HOST, DOLIBARR_LIVE_DB_DATABASE and DOLIBARR_LIVE_DB_USERNAME are not set.');
        }
    }

    /**
     * Call a tool through the MCP server, with a fresh call record.
     *
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     */
    protected function callTool(string $tool, array $arguments = []): TestResponse
    {
        $this->dolibarr->calls = [];

        return DolibarrServer::tool($tool, $arguments);
    }

    /**
     * Assert that a call fails with the given message before reaching
     * Dolibarr.
     *
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     */
    protected function assertRefusedLocally(string $tool, array $arguments, string $message): void
    {
        $this->callTool($tool, $arguments)->assertHasErrors([$message]);

        expect($this->dolibarr->calls)->toBe([], 'A refused call reached Dolibarr: ' . json_encode($arguments));
    }

    /**
     * Assert that values are in the given order. Empty values come first,
     * as MySQL sorts NULL; text compares like a case and accent insensitive
     * collation.
     *
     * @param  list<mixed>  $values
     * @param  'number'|'date'|'text'  $kind
     */
    protected function assertOrdered(array $values, string $order, string $kind, string $label): void
    {
        $collator = new Collator('root');
        $collator->setStrength(Collator::PRIMARY);

        $compare = function (mixed $a, mixed $b) use ($kind, $collator): int {
            $emptyA = $a === null || $a === '';
            $emptyB = $b === null || $b === '';

            if ($emptyA || $emptyB) {
                return $emptyB <=> $emptyA;
            }

            return match ($kind) {
                'number' => (float) $a <=> (float) $b,
                'date' => strtotime((string) $a) <=> strtotime((string) $b),
                'text' => (int) $collator->compare((string) $a, (string) $b),
            };
        };

        for ($i = 1; $i < count($values); $i++) {
            $result = $compare($values[$i - 1], $values[$i]);

            expect($order === 'ASC' ? $result <= 0 : $result >= 0)
                ->toBeTrue(sprintf('%s is not sorted %s at position %d.', $label, $order, $i));
        }
    }

    /**
     * Assert that no field of an object carries a raw timestamp: a key
     * naming a date (date, datep, date_creation, delivery_date, tms,
     * birth) holds null, YYYY-MM-DD or an ISO 8601 date-time. A small
     * number under such a key is a flag (date_start_fill), not a date; a
     * key that merely contains the word (auto_validate,
     * rule_for_lines_dates) names none.
     *
     * @param  array<mixed>  $object
     */
    protected function assertNoRawTimestamps(array $object, string $label): void
    {
        foreach ($object as $field => $value) {
            if (is_array($value)) {
                $this->assertNoRawTimestamps($value, "{$label}.{$field}");

                continue;
            }

            if (! is_string($field) || ! preg_match('/^date|_date$|_date_|^tms$|^birth/', $field) || $value === null) {
                continue;
            }

            if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
                expect(abs((int) $value))->toBeLessThan(100_000, "{$label}.{$field} is a raw timestamp: " . json_encode($value));

                continue;
            }

            expect(is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}([+-]\d{2}:\d{2}|Z))?$/', $value) === 1)
                ->toBeTrue("{$label}.{$field} is not a formatted date: " . json_encode($value));
        }
    }

    /**
     * Assert that the timestamps of date columns are midnight in the
     * configured zone, which is how Dolibarr stores a calendar date: any
     * other time means the zone does not match the Dolibarr server. The
     * zone reported by GET status, when disclosed, must be the same.
     *
     * @param  array<mixed>  $object  Raw object as Dolibarr returns it
     * @param  list<string>  $dateFields
     */
    protected function assertConfiguredZoneMatches(array $object, array $dateFields): void
    {
        $zone = app(DolibarrDates::class)->timezone;

        if (isset($this->status['timestamp_php_tz'])) {
            expect($zone->getName())->toBe($this->status['timestamp_php_tz'], 'DOLIBARR_LIVE_TIMEZONE differs from the zone Dolibarr reports.');
        }

        foreach ($dateFields as $field) {
            $value = $object[$field] ?? null;

            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                expect(CarbonImmutable::createFromTimestamp((int) $value, $zone)->format('H:i:s'))
                    ->toBe('00:00:00', "{$field} is not midnight in {$zone->getName()}.");
            }
        }
    }
}
