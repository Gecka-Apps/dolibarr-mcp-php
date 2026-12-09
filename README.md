# Dolibarr MCP

An MCP server for Dolibarr, with an administration interface, that runs on ordinary PHP hosting.

## Requirements

- PHP 8.4 or 8.5 with the extensions Laravel 13 requires, plus `pdo_sqlite`
- Apache with `mod_rewrite` and `.htaccess` files enabled
- A Dolibarr instance with its REST API module enabled

## Installation

1. Download `dolibarr-mcp-<version>.zip` and check it against the `.sha256` file published next to it. The two `.sig` files next to it are signatures of the zip, which `openssl pkeyutl -verify -pubin -inkey ed25519.pem -rawin -in dolibarr-mcp-<version>.zip -sigfile dolibarr-mcp-<version>.zip.ed25519.sig` checks against the public keys in `app/Support/Release/keys/` of this repository (`ml-dsa-87.pem` for the other one, with OpenSSL 3.5 or later). `gh attestation verify dolibarr-mcp-<version>.zip --repo Gecka-Apps/dolibarr-mcp-php` checks that GitHub built the zip from the tagged source, which anyone can also rebuild, see [docs/development.md](docs/development.md#reproducible-builds).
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

The settings page of the administration interface also shows the installed version and the latest release published on GitHub, and installs it with one button. The server downloads the zip and its two signatures, installs nothing unless the Ed25519 signature verifies against the public key the running version ships (and the ML-DSA-87 one too where OpenSSL 3.5 or later is present), refuses a zip whose version is not the announced one or not newer than the installed one, and a zip holding anything outside `releases/<version>/`, `public/`, `.htaccess` and `current.php`. It then extracts the zip as a manual update would, `current.php` last. The work runs in short steps driven by the page, so a host that cuts requests after 30 seconds is fine, and closing the page only pauses it: the next visit of an administrator carries on. Nothing runs in the background and nothing is sent to GitHub but the requests themselves, with a User-Agent naming the software and its version. The latest release is looked up when an administrator opens the page, at most every 6 hours (`RELEASES_CHECK_HOURS`), or on "Check now". `RELEASES_REPOSITORY` (`owner/name`) and `RELEASES_API_URL` point the lookup at a fork or a mirror speaking the GitHub API. The page says why instead of offering the button when the site does not run from a release zip, when PHP cannot write to the site folder (the Docker image, which is updated by running the new image), or when the zip extension, HTTPS support or the public keys are missing.

Older versions stay under `releases/` and can be deleted once the new version works. To go back to the previous version, write its number in `current.php`. The database is not rolled back.

## Development

```bash
composer install
npm install
php artisan migrate
composer dev
```

`vendor/bin/pest` runs the tests and `bin/build-release` builds the release zip. [docs/development.md](docs/development.md) covers the live tests against a real Dolibarr, how to add a tool or an entity, and how a release is signed.

## License

[GNU Affero General Public License v3.0 or later](LICENSE)

## Authors

**Laurent Dinclaux** <laurent@gecka.nc> — Gecka

---
Built with 🥥 and ☕ by [Gecka](https://gecka.nc) — Kanaky-New Caledonia 🇳🇨
