# Laravel migration notes

## Scope and sources

The rebuildable source in `apps/api/src` is the migration source for this Laravel target. It defines 31 HTTP API operations, Microsoft Entra session exchange, MBOQ read/write workflows, access control, health status, a browser workspace, and provider capability boundaries. Laravel also implements the recovered deployed `GET /api/health` endpoint. SQL definitions in `packages/db/schema/001_initial.sql` through `009_hub_sessions.sql` and the legacy-importer scripts describe the available database contract. They are not proof of the current local database's full schema or of production data.

## Application changes

- Laravel framework is locked to 13.42.0 in Composer manifest and lockfile.
- The current Laravel route inventory matches the 31 recoverable source operations and adds `GET /api/health` plus `GET /api`. The health route counts legacy tables and active items. The root GET dispatcher implements `pos`, `po`, `quote`, `quotes`, `issues`, `questions`, `sources`, `meta`, `draft`, `quotation-options`, `resources`, and `quotation-image` views under the Laravel session and MBOQ read permission; its other observed views and POST dispatcher remain pending. Swagger inventories all 15 operations found in the compiled production bundle, with partial view coverage called out explicitly.
- The original workspace markup is generated from `apps/api/src/ui.mjs` by `npm run sync:laravel-workspace`. This keeps both Elite and Designbooth shells while the frontend's existing JavaScript continues using the same API paths.
- Microsoft ID tokens are verified server-side; only normalized identity claims are stored in `hub_sessions`. The browser session remains opaque, HttpOnly, and SameSite=Lax.
- Business API queries use Laravel's query builder and transactions. MySQL and MariaDB are configured as separate environment-selectable Laravel connections.
- An optional `legacy` connection can point at a separate MySQL-family schema while inheriting the primary host and credentials. This isolates historical `clients`, `quotations`, and `purchase_orders` tables that collide by name with the rebuild contract; it is configured through `DB_LEGACY_*`. The historical SQLite schema and records were restored into a separate local MariaDB database and verified; `GET /api/health` uses this connection.
- `hub_sessions` and Laravel runtime session/cache/queue tables use additive, prefix-specific migrations. Existing same-name tables are validated before use. The migrations intentionally retain their data on rollback.
- The Laravel migrations retain the eight checked-in business SQL contracts byte-for-byte and execute their `CREATE TABLE IF NOT EXISTS` statements only on MySQL/MariaDB. `legacy_import_rows` is a separate append-only source contract. The migrations do not drop tables during rollback.
- `legacy:import-snapshot <file> --source-sha256=<verified-hash>` verifies the exact source artifact and inserts its rows into `legacy_import_rows` in 25-row batches with a unique-key insert-ignore. `legacy:project-mboq` explicitly builds the same catalog, rates, quote, PO, parties, and audit projections as the existing Node `ensureCatalogProjection()` logic. Readiness and request paths do not create schema or import data.
- The local recovered JSON snapshot was imported into the new MariaDB target with the verified SHA-256 and all 41,918 row counts matched by source table. Its MBOQ projection counts match the existing recovery evidence. A read-only inventory of the historical SQLite schema is recorded in [legacy-sqlite-schema-inventory.json](legacy-sqlite-schema-inventory.json): 55 tables including two SQLite/Hostinger metadata objects, 340 columns, 39 foreign-key entries, 15 explicit indexes, zero views, and zero triggers. The business schema was recreated in separate `elite_dashboard_legacy_restore_test`: 54 tables, 41,919 rows, 39 foreign keys, and 67 indexes verified against the SQLite source. Names such as `clients`, `suppliers`, `quotations`, and `purchase_orders` overlap with the rebuild source contract, which is why the optional `legacy` connection points at this separate schema. Endpoint parity for features absent from the 31-operation `apps/api/src` source contract still requires handler migration.

## Runtime configuration

`DB_CONNECTION` accepts `mysql` or `mariadb`. `SESSION_DRIVER=database`, `CACHE_STORE=database`, and `QUEUE_CONNECTION=database` are the defaults, using `laravel_*` tables. No Redis server or Redis PHP extension is required. Laravel's Redis connection configuration remains optional and unused unless explicitly selected in the future.

`DEFAULT_ORGANIZATION_ID` and `MIGRATION_SOURCE_SHA256` scope source-backed API reads and writes. The default source hash identifies the existing migration artifact; override it only when the selected database contains a different verified source snapshot. `GRAPH_ENABLED`, `ZOHO_ENABLED`, `GOOGLE_CONTACTS_ENABLED`, and `META_WHATSAPP_ENABLED` preserve the current fail-closed integration status behavior.

## Swagger maintenance

Edit `docs/openapi.yaml` alongside route or response changes. The feature suite checks the recoverable Laravel API inventory plus 15 observed legacy deployed operations and compares the 25 root dispatcher actions and 26 marketing dispatcher actions with the compiled handler bundles. It checks the implemented root read views against an explicit inventory. Every operation requires a summary and response map; registered Laravel routes are separately compared with the implemented route contract. Swagger entries marked pending are endpoint inventory only and do not imply Laravel implementation.

## Database safety and open compatibility checks

- No Laravel migration has been run against an existing production application database. The local engine inventory, recovered SQLite snapshot, imported target, and isolated MariaDB test schemas are recorded in [LOCAL_DATABASE_INVENTORY.md](LOCAL_DATABASE_INVENTORY.md).
- The Laravel MySQL connection profile has run the API workflow against the compatible local MariaDB protocol endpoint. This validates the `mysql` driver configuration and SQL path on MariaDB, not against an Oracle MySQL server.
- Existing business tables are queried as described in the committed SQL contracts. Any mismatch with the actual installed schema must be resolved from a schema-only inventory before execution; do not issue DDL to make runtime errors disappear.
- Verify backups by restoring into an isolated instance before any cutover. Production remains read-only.
- Run the complete workflow suite on MySQL and MariaDB restores. In-memory SQLite tests are fast behavior checks, not proof of lock semantics, JSON handling, indexes, constraints, stored procedures, triggers, or engine-specific behavior.
- The current checkout's SQL files do not inventory stored procedures/triggers or every production object. Capture those from the real DB read-only before claiming structure preservation.
