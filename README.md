# Dolibarr MCP

An MCP server for Dolibarr, with an administration interface, that runs on ordinary PHP hosting.

## Requirements

- PHP 8.4 or 8.5 with the extensions Laravel 13 requires, plus `pdo_sqlite`
- Apache with `mod_rewrite` and `.htaccess` files enabled
- A Dolibarr instance with its REST API module enabled

## Installation

1. Download `dolibarr-mcp-<version>.zip` and check it against the `.sha256` file published next to it.
2. Extract the zip into the folder that will hold the site. The web server must be able to write to that folder.
3. Point the domain's document root at the `public/` folder. If the hosting panel does not allow that, point it at the folder itself: the `.htaccess` file there sends every request to `public/` and keeps the rest private.
4. Open the site in a browser. The installation screen asks for the Dolibarr address (https), the time zone of the Dolibarr server, the API key of a Dolibarr administrator, and the installation code written in `storage/install-code.txt`, which proves you have access to the site's files.

The first visit creates `.env`, the `storage/` folder and the SQLite database at `storage/database.sqlite`. Those files hold the site's data and settings: back them up, and never delete them when updating.

Each version checks its files on its first visit. If some were damaged or lost during the upload, the site lists them instead of starting: upload the zip again and extract it over the site.

URLs are built from the address of each request. If the site sits behind a proxy or a CDN that hides the public address, set `APP_URL` in `.env` to that address, for example `APP_URL=https://mcp.example.com`. Behind such a proxy, also set `TRUSTED_PROXIES` in `.env` to its addresses or ranges, separated by commas or spaces, for example `TRUSTED_PROXIES=203.0.113.10`: the server then reads the address of each client from `X-Forwarded-For`, and the rate limits count requests per client instead of all together.

The SQL and accounting tools read the Dolibarr database directly, through the connection entered on the settings page. Give the server a dedicated database account limited to reading, with the SELECT privilege only.

Dates are given in the time zone of the Dolibarr server, which its REST API does not disclose. The installation screen proposes the time zone of the browser, and the settings page changes it: choose the PHP time zone Dolibarr shows under Admin Tools > System information > About Dolibarr, for example `Pacific/Noumea`. With another zone, an invoice date can come out as the day before or after. While no zone is chosen, dates are read in UTC.

### Docker

On a server of your own, `compose.yaml` runs the server in a single container, Apache with PHP 8.4, built from the source by the `Dockerfile` next to it. TLS is not part of it: put a reverse proxy in front that terminates HTTPS.

1. Get the source of the version to run and go to its folder.
2. Create a `.env` file next to `compose.yaml` holding the public address and a new application key, with the command below. Compose reads it to fill in `compose.yaml`, it is never copied into the image.
3. Start the server with `docker compose up -d --build`.
4. Point the reverse proxy at `http://127.0.0.1:8080`, then open the public address. The installation screen is the same as above, and `docker compose exec app cat storage/install-code.txt` prints the installation code.

```bash
printf 'APP_URL=https://mcp.example.com\nAPP_KEY=base64:%s\n' "$(openssl rand -base64 32)" > .env
```

`APP_KEY` encrypts the settings and the Dolibarr API keys stored by the server. Back it up: with another key the server can no longer read them and has to be installed again.

`APP_URL` must be the https address clients use. The container only sees the plain HTTP of the proxy, and every URL it gives out, the OAuth discovery documents and redirects included, is built from `APP_URL`.

The port is published on `127.0.0.1` only, `8080` unless `HTTP_PORT` in `.env` says otherwise. The proxy must send `X-Forwarded-For`: Apache takes the client address from it when the request comes from an address listed in `TRUSTED_PROXIES`, by default the private ranges `10.0.0.0/8 172.16.0.0/12 192.168.0.0/16`, and the rate limits count requests per client address. Set `TRUSTED_PROXIES` in `.env`, addresses or ranges separated by spaces, to narrow that list.

The database, the OAuth signing keys and the installation code live in the `storage` volume, mounted at `/app/storage`, so recreating the container keeps them. Back up that volume along with `.env`. Logs go to the container output, read with `docker compose logs`. Other settings, such as `LOG_LEVEL`, go under `environment` in `compose.yaml`.

The first request creates and migrates the database, as on shared hosting, and the health check of the container makes that request right after it starts. To update, get the source of the new version and run `docker compose up -d --build` again: the first request of the new version updates the database, which is never rolled back.

## Update

Extract the zip of the new version over the existing site, overwriting files when asked. This adds the new version under `releases/` and switches `current.php` to it, without touching `.env` or `storage/`. The next request updates the database by itself.

Older versions stay under `releases/` and can be deleted once the new version works. To go back to the previous version, write its number in `current.php`. The database is not rolled back.

## Development

```bash
composer install
npm install
php artisan migrate
composer dev
```

`vendor/bin/pest` runs the unit and feature tests. The `live` group, never part of that run, calls every tool against a real Dolibarr with valid and invalid arguments. It needs the API URL and the key of an administrator of a non-production instance, where it creates and then deletes the records it works on (third parties, documents, projects, products, contacts), all named after "MCP live test", and the PHP time zone of that instance:

```bash
export DOLIBARR_LIVE_URL=https://erp.example.test/api/index.php
export DOLIBARR_LIVE_KEY=<administrator API key>
export DOLIBARR_LIVE_TIMEZONE=Pacific/Noumea
vendor/bin/pest --group=live
```

Optional variables open more of the group; without them the tests that need them are skipped and say why:

- `DOLIBARR_LIVE_DB_HOST`, `DOLIBARR_LIVE_DB_DATABASE`, `DOLIBARR_LIVE_DB_USERNAME` and `DOLIBARR_LIVE_DB_PASSWORD`, with `DOLIBARR_LIVE_DB_PORT`, `DOLIBARR_LIVE_DB_PREFIX` and `DOLIBARR_LIVE_DB_ENTITY` when they differ from the defaults, give the SQL and accounting tools their database.
- `DOLIBARR_LIVE_RESTRICTED_KEY` is the API key of a user without the right to see every third party (`societe.client.voir`), and `DOLIBARR_LIVE_RESTRICTED_SOCIDS` the comma-separated IDs of the third parties that user is sales representative of. The tests of the restriction act as that user.
- `DOLIBARR_LIVE_PAYMENTS=1` lets the payment tests record payments on test invoices. The REST API cannot delete a payment, so those payments and their invoices stay on the instance.
- `DOLIBARR_LIVE_RECORD=1` records the anonymized answers in `tests/Fixtures/Dolibarr` that the feature tests replay.

Run the group against one instance at a time: two runs against the same instance collide on the records they create.

### Adding a tool

A tool is one class in the folder of its domain, `app/Mcp/Tools/<Domain>/<ToolName>.php`, in the namespace `App\Mcp\Tools\<Domain>`, extending `App\Mcp\Tools\DolibarrTool`. The server finds every concrete `DolibarrTool` in those folders by itself, and no other file lists tools. The class carries the `#[Name]` and `#[Description]` attributes and implements `category()`, `requiredRights()`, `schema()` and `run()`. `Customers/GetCustomers.php` is a list tool, `Invoices/GetInvoiceById.php` a detail tool, `Customers/CreateCustomer.php` a write tool and `Analytics/GetSalesSummary.php` an SQL tool.

`DolibarrTool` holds what every domain needs, so a tool does not write it again: `listParameters()`, `listQuery()` and `listResponse()` for a list, `searchQuery()` with `containsCriterion()`, `startsWithCriterion()` and `equalsCriterion()` for a literal search, `statusCriterion()`, `thirdPartyCriterion()` and `withCriteria()` for the `sqlfilters` of a list, `requireVisibleThirdParty()` before creating something for a third party, `createdId()` for the answer of a creation and `deleteAndConfirm()` for a deletion Dolibarr may report without making it. A filter on the third party always goes through `thirdPartyCriterion()`: up to Dolibarr 24 the `thirdparty_ids` parameter lifts the restriction of a user who sees only their own third parties. A tool on an invoice, an order, a supplier order or a proposal also uses the `WorksOnDocuments` trait: reading the document, refusing anything but a draft, finding one of its lines, ranking new lines, carrying every field of a line on update and reading the type of a product. A calendar date given as `YYYY-MM-DD` goes to Dolibarr through `DolibarrDates::timestamp()`. A refusal found before calling Dolibarr is a `ValidationException`, whose message the caller receives.

A tool that works only with some Dolibarr versions declares them with `#[RequiresDolibarr(min: '20.0', max: '23')]`, either bound being optional. Bounds are inclusive and compare on the components they give, so `'23'` covers every 23.x.y. Outside them, the tool is not offered. A detail that changes between versions, such as a parameter or a right name, comes from `$this->version()->pick(['14' => 'old_name', '22' => 'new_name'])`, the value of the newest key the instance has reached. `run()` also finds the version in `$context->version`. A version that cannot be read counts as the newest Dolibarr.

The tests of a tool are `tests/Feature/Mcp/Tools/<Domain>/<ToolName>Test.php`, which replays recorded answers through `InteractsWithMcp`, and `tests/Live/<Domain>/<ToolName>Test.php`, which calls a real Dolibarr through `InteractsWithLiveDolibarr`. `tests/Feature/Mcp/ToolListingTest.php`, `tests/Feature/Mcp/CallTimeAuthorizationTest.php` and `tests/Unit/Mcp/ToolDiscoveryTest.php` check every discovered tool without naming it: listing conditions, closed input schema, annotations of the category, refusal to an unauthorized caller, no description naming a tool the server lacks, a class matching its path and a unique name. Functions and constants declared in a test file are global to the whole suite, so their names carry the name of the tool. A string passed to `__()` needs its entry in `lang/fr.json`.

### Adding an entity

What the server knows about a kind of Dolibarr object sits in `app/Dolibarr/Entities/<Entity>.php`, a class extending `App\Dolibarr\EntityDefinition` named after the entity in StudlyCase: the entity `invoice_template` is `InvoiceTemplate`. Tools and the response shaper name the entity in snake_case (`'invoice'`, `'invoice:full'`), and `EntityDefinition::of('invoice')` finds its class. `summary()` and `standard()` are required, while `sortColumns()`, `dates()`, `lineFields()`, `lineDates()`, `requestedOnly()` and `statuses()` default to nothing. `Customer.php` and `Invoice.php` show the whole contract. A definition reads the version of the instance in `$this->version`. `tests/Unit/Dolibarr/EntityDefinitionTest.php` checks every definition file.

A status filter that the endpoint does not take as a parameter maps each accepted value to its status code in a `STATUS_CODES` constant of the entity, which `statuses()` returns the keys of and the tool passes to `statusCriterion()`.

The fixtures of an entity are in `tests/Fixtures/Dolibarr/<entity>/`, read with `$this->dolibarrFixture('<entity>/<name>')`. `tests/Live/Fixtures/<Entity>FixturesTest.php` records them, passing the raw answers of Dolibarr to `$this->recordFixtures('<entity>', [...])`, which anonymizes and writes them, and fails when a replaced value is still carried by a field the anonymizer kept. Pass the answers as Dolibarr gives them: a field the anonymizer handles badly is fixed in `tests/Live/Support/FixtureAnonymizer.php`, not removed from the answer. A recorder that needs records of a given kind creates them and deletes them afterwards rather than relying on what the instance holds. Recording again draws new synthetic amounts, so the feature tests of that entity need their literal values updated:

```bash
DOLIBARR_LIVE_RECORD=1 vendor/bin/pest --group=live tests/Live/Fixtures/<Entity>FixturesTest.php
```

Before handing over a change, format the files it touches and run the checks:

```bash
vendor/bin/pint <changed files>
vendor/bin/phpstan analyse
vendor/bin/pest
vendor/bin/pest --group=live tests/Live/<Domain>
npm run test
```

### Release

`bin/build-release` builds `dist/dolibarr-mcp-<version>.zip` and its `.sha256` file from the working tree, using the version in `VERSION`. `PHP_BIN`, `COMPOSER_BIN` and `NPM_BIN` choose the commands it runs.

## License

[GNU Affero General Public License v3.0 or later](LICENSE)

## Authors

**Laurent Dinclaux** <laurent@gecka.nc> — Gecka

---
Built with 🥥 and ☕ by [Gecka](https://gecka.nc) — Kanaky-New Caledonia 🇳🇨
