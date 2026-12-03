# Elite Space Interiors Hub (Laravel migration)

This directory contains the Laravel 13.42.0 target for the existing Elite Hub API and workspace. The existing application remains in the repository as the compatibility source until the migration gates are complete.

## Local setup

1. Install PHP 8.3 or newer with `pdo_mysql`, `openssl`, `curl`, `mbstring`, `fileinfo`, and `zip`, plus Composer and Node.js. Set PHP `memory_limit` to at least `512M`; the integrity-checked Source 2 import plan needs this headroom while it is decoded for review and bounded import operations.
2. From the repository root, run `npm run sync:laravel-workspace` to generate the Laravel static workspace views from `apps/api/src/ui.mjs`.
3. In this directory, install PHP dependencies, copy `.env.example` to `.env`, generate `APP_KEY`, and configure the local database credentials.
4. Set `DB_CONNECTION=mysql` or `DB_CONNECTION=mariadb`; keep the same host, database, charset, and credentials when switching compatible engines.
5. Review [migration notes](docs/MIGRATION_NOTES.md) and take a verified backup before running any migration command against a database containing business data.

Swagger UI is served at `/docs/api`; the OpenAPI 3.1 document is at `/docs/openapi.yaml`.

## Local verification

From the repository root, run `npm run verify:laravel-migration` (set `LARAVEL_PHP_BINARY` if PHP is not on `PATH`). The same integrated verifier runs in the read-only Laravel job in `.github/workflows/quality.yml`. The 83-test Laravel suite uses in-memory SQLite; the latest full local run passed 81 tests and skipped 2. The MySQL-family workflow first runs `MigrationFoundationTest` against an empty database whose name ends in `_test`; those fixtures clean up only tables created by each test. It then applies fresh migrations and runs the database compatibility/runtime checks on MySQL 8.4 and MariaDB 10.11. These cover JSON, indexes, foreign keys, unique constraints, transaction rollback, database cache/sessions, and queue-worker execution. The workflow also runs quotation approval/save/autosave, Source 2 import, and quotation/PO export suites against a separate legacy fixture schema, plus an authenticated governed MBOQ API workflow on a fresh schema, for each engine. The quotation suite exercises the `POST /api` save and autosave actions directly. Corresponding suites passed locally on MariaDB 10.4.32 using both Laravel connection profiles (`mysql` and `mariadb`); this does not replace native MySQL 8.4 CI, which remains pending. The full suite is still run on SQLite rather than as one invocation on a MySQL-family database.
