# Shipped API inventory and migration status

## Evidence boundary

The shipped application bundle at `elite-mboq-hostinger-deploy-fixed/dist/server` exposes more routes and business actions than the rebuildable API source under `apps/api/src`. Route and action names below were statically inspected from the local compiled bundle. The bundle is not a maintainable source tree: minification, bundled SQLite/D1 assumptions, and missing original source maps limit the confidence of a safe direct port. No handlers in this inventory are represented as implemented by Laravel unless they are also registered in `routes/api.php`.

## Paths discovered in the deployed bundle

| Path | Methods | Laravel status |
| --- | --- | --- |
| `/api` | GET, POST | Partial GET port (`pos`, `po`, `quote`, `quotes`, `resources`, `quotation-image`, `quotation-options`); other views and POST actions pending |
| `/api/backup` | GET | Pending; complete business data and image export |
| `/api/export` | GET | Pending; authorized business export |
| `/api/health` | GET | Implemented; reads legacy table counts and active item count |
| `/api/marketing` | GET, POST | Pending; marketing views and action dispatcher |
| `/api/marketing/google/start` | POST | Pending; Google Contacts OAuth start |
| `/api/marketing/google/callback` | GET | Pending; Google Contacts OAuth callback |
| `/api/marketing/jobs` | POST | Pending; bearer-protected background contacts worker |
| `/api/marketing/webhook` | GET, POST | Pending; Meta verification and signed event receiver |
| `/api/marketing/whatsapp/status` | GET | Pending; status-only, test-only WhatsApp capability |
| `/api/source-import` | GET, POST | Pending; checkpointed, bounded source import workflow |

The inventory covers 15 HTTP operations across 11 paths. `GET /api/health` is implemented in Laravel and reads the separately configured `legacy` connection. `GET /api` currently implements twelve read views; its other three observed views and POST actions remain pending. An OpenAPI path entry alone does not implement dispatcher action semantics. The OpenAPI file records statically observed action names as extensions and labels unported operations `x-laravel-implementation: pending`.

## Observed dispatcher actions

`POST /api` action values observed in the shipped handler:

`add-client`, `add-terms-template`, `apply-deduplication`, `approve`, `approve-quote`, `autosave-quote`, `cleanup-content`, `content`, `delete-draft`, `import-rates`, `number-records`, `organise`, `question`, `quotation-number`, `quotation-tracking`, `rate`, `recipe`, `resolve`, `resource`, `save-item`, `save-quote`, `seed`, `seed-complete`, `unit`, and `upload-quotation-image`.

`GET /api` view selectors observed in the shipped handler (default `items`):

`detail`, `draft`, `duplicates`, `issues`, `items`, `meta`, `po`, `pos`, `questions`, `quotation-image`, `quotation-options`, `quote`, `quotes`, `resources`, and `sources`. Laravel currently implements `draft`, `issues`, `meta`, `po`, `pos`, `questions`, `quote`, `quotes`, `quotation-image`, `quotation-options`, `resources`, and `sources`; those views require the opaque Laravel session and MBOQ read permission. `draft` reloads the latest or selected draft and hydrates saved item data while indicating missing source items. `meta` retains the original static import statistics and category/stage totals while returning live active-item and content counts. `quote` includes tracking, approval state, custom line data, draft recovery details, and the latest family purchase order. `quotes` returns tracked quotation rows with approval counts and separately numbered unattached drafts. `quotation-options` idempotently materializes client choices derived from legacy quotations and returns available terms templates. The remaining views require porting. The handler reads `action`, `category`, `id`, `match`, `offset`, `q`, `status`, `table`, and `unit` query parameters. `quotation-image` returns JPEG bytes.

`POST /api/marketing` action values observed in the shipped handler:

`initialize`, `source`, `previewImport`, `applyImport`, `rollback`, `classify`, `consent`, `exclude`, `resolveConflict`, `merge`, `undoMerge`, `saveCampaign`, `approveCampaign`, `queueCampaign`, `cancelCampaign`, `media`, `draftTemplate`, `metaTemplates`, `internalTest`, `syncRunner`, `syncStart`, `syncStep`, `syncAccept`, `daily`, `disconnect`, and `role`.

These are identifiers, not a complete request/response schema. Full parity requires continued reverse-engineering and regression against a restored, isolated database. The recovered business snapshot is preserved in `legacy_import_rows`; it is not by itself a substitute for missing handler logic or the exact live schema.

## Current Laravel contract

The Laravel application registers the 31 operations from `apps/api/src/server.mjs`, plus `GET /api/health`, and verifies those against its OpenAPI paths. Swagger documents all 15 operations observed in the shipped bundle; 14 remain pending implementation. Production was not contacted or modified during this analysis.
