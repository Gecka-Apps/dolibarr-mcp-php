# Development guide

Dolibarr MCP exposes the Dolibarr REST API to a language model as a set of tools. Each tool is called with the API key of the connected user, so Dolibarr enforces that user's rights; the server adds per-user permissions of its own (read, write, delete, SQL, accounting) and never writes to the Dolibarr database.

This guide covers the local environment, the test suites, the contract of a tool and of an entity, and the release process.

## Local environment

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate
composer dev
```

`composer dev` runs the PHP server and Vite. The server keeps its own data (users, settings, OAuth clients) in SQLite.

## Project layout

| Path | Contents |
|---|---|
| `app/Mcp/Tools/<Domain>/` | Tools, one class each |
| `app/Mcp/Tools/DolibarrTool.php` | Base class of every tool |
| `app/Dolibarr/Entities/` | Entity definitions: fields, dates and sort columns of each kind of Dolibarr object |
| `app/Dolibarr/` | REST client, read-only SQL gateway, date conversion, Dolibarr version |
| `app/Http/`, `routes/api.php` | Backend of the administration interface |
| `resources/js/` | Administration interface (Vue 3, Vuetify) |
| `app/Support/Release/` | Behaviour of a deployed release: provisioning, integrity check, schema upgrade, signatures |
| `tests/Unit/`, `tests/Feature/` | Tests running without Dolibarr |
| `tests/Live/` | Tests calling a real Dolibarr |

## Tests

```bash
vendor/bin/pest
vendor/bin/phpstan analyse
vendor/bin/pint --test
npm run test
npm run lint
```

### Live tests

The `live` group is excluded from a plain `vendor/bin/pest` run. It calls every tool against a real Dolibarr, with valid and invalid arguments, and creates then deletes the records it works on (third parties, documents, projects, products, contacts), all named after "MCP live test". It must run against a development instance.

```bash
export DOLIBARR_LIVE_URL=https://erp.example.test/api/index.php
export DOLIBARR_LIVE_KEY=<API key of a Dolibarr administrator>
export DOLIBARR_LIVE_TIMEZONE=Pacific/Noumea
vendor/bin/pest --group=live
```

`DOLIBARR_LIVE_TIMEZONE` is the PHP time zone of the instance. Two runs against the same instance collide on the records they create.

The following variables are optional. A test that needs one that is not set is skipped and says so.

| Variable | Purpose |
|---|---|
| `DOLIBARR_LIVE_DB_HOST`, `_DATABASE`, `_USERNAME`, `_PASSWORD` | Database of the SQL and accounting tools. `_PORT`, `_PREFIX` and `_ENTITY` are needed only when they differ from the defaults. |
| `DOLIBARR_LIVE_RESTRICTED_KEY` | API key of a user without the right `societe.client.voir`, who therefore sees only their own third parties. The tests of that restriction act as this user. |
| `DOLIBARR_LIVE_RESTRICTED_SOCIDS` | Comma-separated IDs of the third parties that user is sales representative of. |
| `DOLIBARR_LIVE_PAYMENTS=1` | Enables the payment tests. The REST API cannot delete a payment: those payments and their invoices remain on the instance. |
| `DOLIBARR_LIVE_RECORD=1` | Records the anonymized answers replayed by the feature tests, see [Fixtures](#fixtures). |

## Tools

A tool is a class extending `App\Mcp\Tools\DolibarrTool`, located at `app/Mcp/Tools/<Domain>/<ToolName>.php` in the namespace `App\Mcp\Tools\<Domain>`. The server discovers the concrete classes of those folders; no registry lists them.

### Contract

`get_contacts`, in full:

```php
#[Name('get_contacts')]
#[Description('Get a paginated list of contacts (people and addresses of third parties) from Dolibarr, optionally only those of one third party. It does not search by name.')]
class GetContacts extends DolibarrTool
{
    public function category(): ToolCategory
    {
        return ToolCategory::Read;
    }

    public function requiredRights(): array
    {
        return ['societe.contact.lire'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->listParameters($schema, 'contact', 'contacts'),
            'socid' => $schema->integer()
                ->min(1)
                ->description('Only the contacts of this third party, by its numeric Dolibarr ID. Default: contacts of every third party.'),
        ];
    }

    protected function run(Request $request, McpContext $context): Response
    {
        $query = $this->listQuery($request, 'contact');

        if ($request->filled('socid')) {
            $query = $this->withCriteria($query, [$this->thirdPartyCriterion($request->integer('socid'))]);
        }

        return $this->listResponse($request, 'contact', $context->client->list('contacts', $query));
    }
}
```

| Member | Meaning |
|---|---|
| `#[Name]` | Name the model calls, unique, in snake_case |
| `#[Description]` | Text the model reads to choose the tool: what it does, and what it does not |
| `category()` | `ToolCategory::Read`, `Write`, `Delete`, `Sql` or `Accounting`. An administrator grants each category per user; a tool of a category the user lacks is neither listed nor callable |
| `requiredRights()` | Dolibarr rights the user must hold, under their Dolibarr names. Without them the tool is not listed |
| `schema()` | Arguments. The schema is closed: an undeclared argument is refused |
| `run()` | The call to Dolibarr through `$context->client`, which carries the API key of the user |

Arguments carry the names of the Dolibarr API (`socid`, `fourn_id`, `tva_tx`); their description explains them to the model.

Reference implementations: `Contacts/GetContacts.php` (list), `Invoices/GetInvoiceById.php` (detail), `Customers/CreateCustomer.php` (write), `Customers/DeleteCustomer.php` (delete), `Analytics/GetSalesSummary.php` (SQL).

### Base class

`DolibarrTool` provides what is common to every domain:

| Method | Purpose |
|---|---|
| `listParameters()`, `listQuery()`, `listResponse()` | Arguments, query and answer of a list: `limit`, `page`, sort, `fields` |
| `detailParameters()` | Arguments of a detail tool |
| `searchQuery()` | Query of a search on user text, built from `containsCriterion()`, `startsWithCriterion()` or `equalsCriterion()`, which take the text literally |
| `statusCriterion()` | Filter of a list on a status |
| `thirdPartyCriterion()` | Filter of a list on a third party |
| `withCriteria()` | Adds criteria to the `sqlfilters` of a query |
| `requireVisibleThirdParty()` | Refuses a third party the user cannot see, before something is created for it |
| `createdId()` | Answer of a creation |
| `deleteAndConfirm()` | Deletes, then checks the record is gone: Dolibarr may report a deletion it did not make |
| `nothingToChange()` | Refusal of an update that changes nothing |
| `json()` | JSON answer |

A filter on a third party always goes through `thirdPartyCriterion()`. Up to Dolibarr 24.0.3, the `thirdparty_ids` parameter of the API lifts the restriction of a user who sees only their own third parties.

Tools take calendar dates as `YYYY-MM-DD` and pass them to Dolibarr through `DolibarrDates::timestamp()`, which converts them in the time zone of the instance.

A refusal decided before calling Dolibarr is a `ValidationException`, whose message the caller receives.

### Documents

Tools on invoices, orders, supplier orders and proposals use the `WorksOnDocuments` trait:

| Method | Purpose |
|---|---|
| `fetchDocument()` | Reads the document |
| `requireDraft()` | Refuses anything but a draft |
| `documentLine()` | Finds one line of the document |
| `nextLineRank()`, `withInlineRanks()` | Rank of new lines |
| `lineUpdatePayload()` | Payload of a line update carrying every other field of the line, which Dolibarr would otherwise reset |
| `lineRuleError()`, `inlineLinesError()`, `productTypeChangeError()` | Rule of document lines: `desc` and `product_type` are required on a free line, and `product_type` is refused with a `product_id` |
| `productType()` | Type of a product, sent with a line where Dolibarr does not derive it |

### Dolibarr versions

A tool available only on some versions declares them, and is not offered outside them:

```php
#[RequiresDolibarr(min: '20.0', max: '23')]
```

Both bounds are optional and inclusive. A bound compares on the components it gives: `'23'` covers every 23.x.y.

A detail that differs between versions, such as the name of a parameter or of a right, is picked from the version of the instance:

```php
$name = $this->version()->pick(['14' => 'old_name', '22' => 'new_name']);
```

`pick()` returns the value of the newest key the instance has reached. `run()` also reads the version in `$context->version`. A version that cannot be read counts as the newest Dolibarr.

### Tests of a tool

| File | Scope |
|---|---|
| `tests/Feature/Mcp/Tools/<Domain>/<ToolName>Test.php` | Replays recorded answers of Dolibarr through the `InteractsWithMcp` trait: what the tool sends, and what it answers |
| `tests/Live/<Domain>/<ToolName>Test.php` | Calls a real Dolibarr through the `InteractsWithLiveDolibarr` trait: Dolibarr behaves as the tool expects |

`tests/Feature/Mcp/ToolListingTest.php`, `tests/Feature/Mcp/CallTimeAuthorizationTest.php` and `tests/Unit/Mcp/ToolDiscoveryTest.php` run on every discovered tool without naming it. They check the listing conditions, the closed input schema, the annotations of the category, the refusal to an unauthorized caller, that no description names a tool the server lacks, that the class matches its path, and that the name is unique.

Functions and constants declared in a Pest file are global to the whole suite: their names carry the name of the tool. A string passed to `__()` needs its entry in `lang/fr.json`.

### Checks

```bash
vendor/bin/pint <changed files>
vendor/bin/phpstan analyse
vendor/bin/pest
vendor/bin/pest --group=live tests/Live/<Domain>
npm run test
```

## Entities

An entity definition states what the server knows about one kind of Dolibarr object. Tools and the response shaper name the entity in snake_case (`'invoice'`, `'invoice:full'`); its class carries the same name in StudlyCase, `app/Dolibarr/Entities/InvoiceTemplate.php` for `invoice_template`, and extends `App\Dolibarr\EntityDefinition`. `EntityDefinition::of('invoice')` resolves it.

| Method | Required | Meaning |
|---|---|---|
| `summary()` | yes | Fields of an item in a list |
| `standard()` | yes | Fields of a detail answer |
| `sortColumns()` | no | Fields a list can be sorted on, with their SQL column |
| `dates()` | no | Date fields, each a calendar day or a moment |
| `lineFields()`, `lineDates()` | no | The same for the lines of a document |
| `requestedOnly()` | no | Fields returned only when requested by name, personal data for instance |
| `statuses()` | no | Values accepted by a status filter |

`Customer.php` and `Invoice.php` implement the whole contract. A definition reads the version of the instance in `$this->version`. `tests/Unit/Dolibarr/EntityDefinitionTest.php` checks every definition file.

Where the endpoint does not take the status as a parameter, the entity maps each accepted value to its status code in a `STATUS_CODES` constant; `statuses()` returns its keys and the tool passes the constant to `statusCriterion()`.

## Fixtures

Feature tests replay anonymized answers of a real Dolibarr, stored in `tests/Fixtures/Dolibarr/<entity>/` and read with `$this->dolibarrFixture('<entity>/<name>')`. `tests/Live/Fixtures/<Entity>FixturesTest.php` records them:

```bash
DOLIBARR_LIVE_RECORD=1 vendor/bin/pest --group=live tests/Live/Fixtures/<Entity>FixturesTest.php
```

A recorder passes the raw answers of Dolibarr to `$this->recordFixtures('<entity>', [...])`, which anonymizes and writes them, and fails when a replaced value is still carried by a field the anonymizer kept. A field the anonymizer handles badly is corrected in `tests/Live/Support/FixtureAnonymizer.php`, not removed from the answer.

A recorder creates the records it needs and deletes them afterwards, without relying on what the instance holds. Recording again draws new synthetic amounts, so the literal values in the feature tests of that entity have to follow.

## Releases

`bin/build-release [commit]` builds `dist/dolibarr-mcp-<version>.zip` and its `.sha256` file from a commit, `HEAD` by default, with the version read from `VERSION` in that commit. `PHP_BIN`, `COMPOSER_BIN` and `NPM_BIN` set the commands it runs.

A deployed server migrates its database when the version of the code is higher than the one it last migrated to. A release that changes the schema therefore always carries a new version number.

### Reproducible builds

The zip depends on the commit alone. Nothing of the working tree enters it, and every entry carries the date of the commit and fixed permissions. The same commit built with the same versions of PHP, Composer, Node and npm gives the same zip, byte for byte, on any machine: anyone can check that a published zip holds the public source and nothing else by building its tag and comparing the sha256.

The versions a release is built with are those of the `env` block of `.github/workflows/release.yml`.

### Publication

| Step | Where | Result |
|---|---|---|
| Push the tag `v<version>` | Developer | The `Release` workflow builds the zip from the tag, attests its provenance and creates a draft release holding the zip and its `.sha256` |
| `bin/build-release` on the tag | Machine holding the private keys | The same zip, and its two signatures |
| `bin/publish-release` | Same machine | Refuses a zip whose sha256 differs from the one GitHub built, verifies the attestation, adds the signatures to the draft and publishes it |

A published release therefore carries three independent proofs: the attestation, that GitHub built the zip from the tagged commit; the reproducible build, that anyone can obtain the same zip from that commit; the signatures, that the holder of the release keys approved it.

Run by hand from the Actions tab, the workflow builds a branch and reports the sha256 without creating a release.

### Signatures

A release zip carries two detached signatures, `dolibarr-mcp-<version>.zip.ed25519.sig` and `dolibarr-mcp-<version>.zip.ml-dsa-87.sig`.

`bin/release-keys` creates the two private keys once, in `~/.config/dolibarr-mcp/release-keys` or in the folder `RELEASE_KEYS` names, and writes their public halves to `app/Support/Release/keys/`. The public keys are committed: every release ships them to verify the next one. The script requires OpenSSL 3.5 or later; `--passphrase` encrypts the private keys, and `bin/build-release` then asks for the passphrase when it signs.

Without the private keys, `bin/build-release` builds the zip unsigned and reports it.

`App\Support\Release\ReleaseSignature` verifies a zip against the shipped public keys. The Ed25519 signature is always required; the ML-DSA-87 signature is required wherever the OpenSSL of the server supports it, from 3.5 on.
