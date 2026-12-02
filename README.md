# Elite Space Interiors Hub (Laravel migration)

This directory contains the Laravel 13.42.0 target for the existing Elite Hub API and workspace. The existing application remains in the repository as the compatibility source until the migration gates are complete.

## Local setup

1. Install PHP 8.3 or newer with `pdo_mysql`, `openssl`, `curl`, `mbstring`, `fileinfo`, and `zip`, plus Composer and Node.js.
2. From the repository root, run `npm run sync:laravel-workspace` to generate the Laravel static workspace views from `apps/api/src/ui.mjs`.
3. In this directory, install PHP dependencies, copy `.env.example` to `.env`, generate `APP_KEY`, and configure the local database credentials.
4. Set `DB_CONNECTION=mysql` or `DB_CONNECTION=mariadb`; keep the same host, database, charset, and credentials when switching compatible engines.
5. Review [migration notes](docs/MIGRATION_NOTES.md) and take a verified backup before running any migration command against a database containing business data.

Swagger UI is served at `/docs/api`; the OpenAPI 3.1 document is at `/docs/openapi.yaml`.

## Local verification

From the repository root, run `npm run verify:laravel-migration` (set `LARAVEL_PHP_BINARY` if PHP is not on `PATH`). Feature tests use in-memory SQLite and do not connect to MySQL/MariaDB. MySQL and MariaDB behavior still needs separate integration runs against isolated database restores before release.
