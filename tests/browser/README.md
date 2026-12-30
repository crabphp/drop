# Browser checks

Install dependencies with `npm ci --no-audit --no-fund`; install a browser with `npx playwright install chromium` if it is not already available.

Start the fixture in a **new visible terminal** from the app root:

```sh
APP_URL=http://127.0.0.1:8096 \
DB_DATABASE="$PWD/storage/browser-test.sqlite" \
ADMIN_TOKEN=sample \
php tests/browser/serve.php
```

The fixture refuses to use any other database path. It uses real Crab routes, templates, SQLite, authentication and R2 signing, but sends every storage request to the fake bucket in `r2.mjs`; no R2 credentials or external API calls are needed. The Playwright scripts start that bucket on ports 8097 and 8098 (this needs `openssl` for a throwaway certificate) and point Chromium to it. It checks signatures and signed lengths itself and applies the CORS rule of `deploy/r2-cors.json`. This is not a production entrypoint.

Run in another visible terminal:

```sh
npm run test:browser
```

`multipart.mjs` sends a random 200 MB file in parts: failing and refused parts, progress, whole and `Range` downloads, cancel, resuming after a reload and a lost connection, and a bucket that hides the `ETag` header. It writes about 1.5 GB to the temporary directory and removes it.

`run.mjs` checks picker uploads, whole-screen drag/drop, immutable upload headers, copy-link, download redirects, login/logout, minimal UI without a header/footer, the 100dvh height cap with scrolling upload results, and light/dark layouts at 320, 390 and 1440 pixels. It also checks changing the system theme without reloading. Screenshots go in ignored `tests/browser/artifacts/`.

Stop the fixture after a run. Before starting a fresh run, remove only its disposable `storage/browser-test.sqlite`, `storage/browser-test.sqlite-wal` and `storage/browser-test.sqlite-shm` files while the fixture is stopped. Do not delete or replace the real `storage/database.sqlite`.

The fixture uses file-backed SQLite because Crab resets pre-server connections when starting; a pre-migrated `:memory:` database would disappear. PHP unit tests run in-process without that lifecycle and safely use `:memory:`.
