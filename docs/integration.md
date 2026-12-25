# Integration — how the plugin talks to ContentiQ

This covers the wire relationship between this Craft plugin and the ContentiQ Laravel app: which side initiates requests, the four endpoints involved, how a request authenticates and resolves to a project, the read-only-export/explicit-ack contract that governs ContentiQ's own state, the shape of what comes back over the wire, and where the connection settings and per-project overrides live. It does not cover what happens to the data once it's inside Craft — see [import-pipeline.md](import-pipeline.md) for that.

Verified against code 2026-09-21.

## Pull-only — Craft fetches, ContentiQ never pushes

There is no webhook receiver, no inbound route ContentiQ calls to notify Craft of new content. Every sync is Craft-initiated: a human triggers it (CP button, CLI command, sidebar widget), Craft's plugin makes an outbound HTTP request to the ContentiQ instance, and the response is imported. ContentiQ has no way to reach into a Craft install on its own. This is why the plugin needs a queue job chain for full syncs (`StageRunJob` → `ImportPagesJob` → `PostPassJob` → `FinaliseRunJob` — see [import-pipeline.md](import-pipeline.md#the-job-chain--phase-by-phase)) rather than a request-scoped fetch — content volume plus image downloads can exceed a single HTTP request's timeout budget, but there's no other reason a "sync" is anything more than "GET, then write."

## The four endpoints

All requests are made via `Craft::createGuzzleClient()`, never `file_get_contents()` or curl directly — this picks up `config/guzzle.php` settings and correctly handles self-signed certs on local dev domains. Every call is authenticated with `Authorization: Bearer {apiKey}` and no project id appears anywhere in a URL — the project is resolved server-side from the key itself (see below).

Client code: `src/services/ContentIQApiService.php`. Read it directly for the exact request/response shapes; the summary below is purpose and timeout behaviour only.

| Endpoint | Method | Service method | Purpose | Timeout / connect-timeout |
|---|---|---|---|---|
| `/api/v1/export` | GET | `fetchExport()` — `src/services/ContentIQApiService.php:33` | Full project batch export — every page. Used by the Sync screen (tree preview and `StageRunJob`'s `source=api` fetch) and the CLI. | Caller-overridable; defaults to 120s / 10s. The Sync screen's tree-preview call passes a short override (`timeout: 20, connectTimeout: 5` — `src/controllers/CpController.php:661`) so a slow ContentiQ instance doesn't hang the page load; `StageRunJob` uses the defaults for the real fetch. |
| `/api/v1/globals` | GET | `fetchGlobals()` — `src/services/ContentIQApiService.php:60` | Its docblock describes it as a standalone globals-only refresh, but the only actual caller in this codebase is `CpController::actionMappings()` (`src/controllers/CpController.php:98`), which reads `data.globals.collections[]` off the response to populate the CP Mappings screen's collection dropdown. The batch export's own `globals` key (see below) is what actually feeds the globals import itself — this endpoint is not on that path. | Fixed 120s / 10s (no override parameter). |
| `/api/v1/pages/{slug}/export` | GET | Called inline (not via `ContentIQApiService`) from `CpController::actionWidgetSync()` — `src/controllers/CpController.php:1136` | Single-page export for the sidebar widget's per-entry Sync button. | 30s / 10s, set inline at the call site. |
| `/api/v1/pages/ack` | POST | `ackPages()` — `src/services/ContentIQApiService.php:94` | Acknowledges pages genuinely written this run (body: `{"page_ids": [...]}`). See the read-only-export contract below — this is the only call that mutates state on the ContentiQ side. | 15s / 10s. |

An empty `$pageIds` to `ackPages()` is a no-op — no request is made, so callers never need to guard the call themselves (`src/services/ContentIQApiService.php:96`).

Both GET helpers share one private method, `_get()` (`src/services/ContentIQApiService.php:168`), which does the actual Guzzle call and JSON decode.

**The three asset feeds (schema 1.12.0)** are read with the same key and send no
capabilities header: `GET assets/moved` and then `GET assets/fingerprints`
(both every sync, 15s timeout) and
`GET assets/unfiled?after={id}` (only "Also import Unsorted files", 100 a page).
A 404 from either of the first two is an older ContentiQ and is silent; any other failure is one
warning on the report and the sync carries on. All v1 routes share 60 requests a
minute; the Unsorted job waits out a 429. See [assets.md](assets.md#moved-and-unsorted-files-export-1120-1480).

## Auth: Bearer key with embedded project slug

The API key has the shape `ciq_{project-slug}_{32chars}`. The Craft side never stores a separate `projectSlug` setting — there is no such field on `Settings` (`src/models/Settings.php`) or in `config/contentiq.php`'s merged defaults (`src/services/ImportService.php:1094`). The whole key is sent as the Bearer token on every request; the ContentiQ server parses the slug out of it and resolves the project from that — this plugin doesn't need to know or send the slug anywhere in a URL.

The one place this repo parses the slug itself is purely cosmetic: `CpController` (`src/controllers/CpController.php:680-691`) strips the `ciq_` prefix and takes everything up to the last underscore, to print a "Project: {slug}" label on the Sync screen. If that parse fails (key doesn't start with `ciq_`, or has no further underscore) it just shows an empty slug — it has no effect on any request.

If an existing project config YAML still has an old `projectSlug` key from a previous plugin version, it's harmless — nothing reads it anymore.

## Read-only export + explicit ack contract

Before 2026-08-21, ContentiQ flipped a page's status (and armed structure locks) the moment its export GET was served — meaning a preview fetch (the Sync screen loading its tree, or a dry-run) could silently mutate ContentiQ's own state. That's gone: **the export GETs are now read-only** on the ContentiQ side. The only way ContentiQ learns a page was actually imported is the explicit `POST /api/v1/pages/ack` call.

On the Craft side, `ackPages()` is only ever called with the ids of pages that were genuinely written this run:

- `FinaliseRunJob`'s `ack` step (`_runAckStep()`, `src/jobs/FinaliseRunJob.php`) builds the ack list from the run's `contentiq_sync_pages` rows once `importing`/`postpass` finish — `SyncRunService::pagesToAck()`, filtering out anything `skippedLocked`, `skippedDeselected`, or `skipped` (an unmapped content type), and anything with no `entryId`/`contentiq_page_id` or already `acked_at`. It calls `ackPages()` **chunked at 500** (the API's own `max:500`), stamping `acked_at` per row as each chunk succeeds — so a resumed `ack` step (after a killed worker) only resends the rows it didn't already get through, not the whole run again. Runs for `source=api` (CP Sync and `sync/run` against the live API) and `source=upload`; skipped entirely for `source=cli` — see the next bullet for what that means for uploads specifically.
- `CpController::actionWidgetSync()` sends a single-page ack immediately after a successful single-entry sync — `src/controllers/CpController.php:1231-1240`, unchanged by the batched pipeline (the widget stays synchronous, no run row).
- The CLI's standalone `import` action (`ImportController`, unrelated to the batched pipeline) and a CP-uploaded JSON file **still never result in an ack call reaching ContentiQ** — `ImportController` was never wired to `ackPages()` at all, and although `CpController::actionRunImport()` (upload) now runs through the same job chain as CP Sync (see [import-pipeline.md](import-pipeline.md#the-job-chain--phase-by-phase)), `FinaliseRunJob`'s `ack` step explicitly skips `source=upload`/`cli` in its own check (`in_array($run->source, ['upload', 'cli'], true)`) — a previously-exported (or hand-authored) JSON file has no live-fetched ContentiQ page ids worth acknowledging against in the same sense a fresh API pull does.

**Ack failure is non-fatal.** A failed `ackPages()` call (network error, non-2xx, malformed JSON) is a run warning, never an error — the pages were still imported into Craft successfully; only ContentiQ's own bookkeeping is behind. `FinaliseRunJob` records this in `run.state.ackWarning` (persisted so a resumed execution — a fresh PHP process — can still find it) and the `report` step folds it into the run result, flipping the run status to `warnings`. Because the export GET didn't mutate anything, a page that failed to ack simply stays in ContentiQ's pending-import state and gets reprocessed (ack retried) on the next sync — nothing is lost, there's no divergent state to reconcile.

## The export envelope

Every page object has the same top-level shape: `document` (slug, title, id, parent_slug, is_homepage, content_type, depth), `seo`, `blocks` — for collection children, `content` can also be present: alongside `blocks[]` when the editor explicitly marked one or more Body Text sections (holding just those marked sections, merged in page order), or standing alone in place of `blocks` when no ranges are marked up at all. See [import-pipeline.md](import-pipeline.md) for the full contract. Regular pages never carry a `content` key. The envelope also carries an optional top-level `globals` key on the batch/sync envelope. Batch exports (`/api/v1/export`) wrap pages in a top-level `pages` array; single-page exports (`/api/v1/pages/{slug}/export`) return one page object directly. The plugin detects which shape it received by checking for a top-level `pages` key — `SyncPlanner::plan()` (`src/services/SyncPlanner.php`) for a pipeline run, `ImportController::actionImport()` for the standalone CLI path.

This doc only gives you the shape — for exact field names and the `nodes` ProseMirror-ish rich text format, read a real export file directly, or `src/config/defaults.php`'s header comment for the handler vocabulary; block-level field detail belongs to [block-mapping.md](block-mapping.md), not here.

## Config surface

Two layers: connection settings (URL + key), and behavioural config.

**Connection** — `src/models/Settings.php`. Two plain string properties, `contentiqUrl` and `apiKey`, saved through Craft's normal plugin-settings/project-config mechanism. The CP settings form (`src/templates/_cp/settings.twig`) uses `autosuggestField` with `suggestEnvVars: true`, so an editor *can* reference an environment variable (conventionally named something like `CONTENTIQ_URL` / `CONTENTIQ_API_KEY`, though nothing in the plugin hardcodes those names — it's just a suggestion UI). What's actually stored in project config is the env var reference (e.g. `$CONTENTIQ_API_KEY`), not the secret. Every read site resolves it at call time with `craft\helpers\App::parseEnv()` — never read the raw setting directly. `Settings::validateParsedUrl()` validates the *resolved* URL, not the raw string, so a `$SOME_ENV_VAR` placeholder doesn't fail validation for looking like a non-URL.

Both `contentiqUrl`/`apiKey` and `collectionMappings` are saved through Craft's standard plugin-settings mechanism, which persists into **project config** (`config/project/`) — committed to the repo like any other project config change. Because only the env var *reference* is stored (never the resolved secret), this is safe to commit, but it also means every environment that runs this plugin needs its own matching env var defined — a project config sync alone does not carry the actual URL/key value across environments, only which variable name to look it up from.

**Behaviour** — `config/contentiq.php`, merged over `src/services/ImportService.php:1094`'s hardcoded defaults via `array_replace_recursive`. Read that defaults array directly for the current full set; the ones with non-obvious effects:

- `content_types` — collection-child routing (slug → section/entryType/contentField/headingField/blocksField). This is actually a three-layer merge (defaults.php ← CP Mappings screen settings ← this config key), and the config file always wins per-slug. See `ImportService::_getContentTypesMap()` (`src/services/ImportService.php:769`) and [import-pipeline.md](import-pipeline.md).
- `blockOverrides` — replaces a block-type mapping from `src/config/defaults.php` entirely (not merged field-by-field). See [block-mapping.md](block-mapping.md).
- `slugMap` — an optional, explicit Craft slug → ContentiQ slug override for the sidebar widget's single-page fetch (`CpController::actionWidgetSync()`). Only needed when a page's ContentiQ slug genuinely differs from its Craft slug: absent an override, the widget resolves the ContentiQ locator itself — the homepage Single via ContentiQ's `__home__` locator, and any previously synced entry via its stored `contentiq_entry_syncs.contentiq_page_id` — falling back to the Craft slug only when neither applies (`src/controllers/CpController.php:1230-1250`). It is not applied anywhere in Craft-side entry lookup (`ImportService::findExistingEntry()` never touches it) — this remains a one-directional translation for outbound API calls only. A locator that still 404s returns a message naming how it was looked up and what to do next (add a `slugMap` entry, or run a full Sync so the entry's ContentiQ id gets stored) — see [cp-and-widget.md](cp-and-widget.md).
- `preserveBlockIdentity` — off by default; rewrites the Matrix save path to reuse existing nested-block element ids instead of always creating new ones. This is entirely internal to Craft's own save behaviour, not part of the ContentiQ wire contract — see [block-mapping.md](block-mapping.md#diff-aware-matrix-writes-preserveblockidentity) and [import-pipeline.md](import-pipeline.md) for what it changes.
- `assetFolderStrategy` (`'flat'` default | `'sitemap'`) and `documentVolume` (default `'documents'`) — since 1.25.0, control where page-level `assets[]`/`files[]` (and, under `'sitemap'`, every other image) get filed, and whether a drifted reuse gets relocated. See [assets.md](assets.md).
- `postDate` — `{pages: bool, collections: bool}`, both default `true`. Writes `document.original_publication_date` onto the entry's native `postDate` attribute, overwriting on both create and update (whole-page replace). A false toggle, or a null/empty date, leaves `postDate` completely untouched; an unparseable date string adds a page warning and leaves it untouched too. Homepage uses the `pages` toggle. See [import-pipeline.md](import-pipeline.md).
- `redirects` — `{enabled: bool, httpCode: int}`, defaulting to `true`/`301`. Drives PASS 4 of `runPostPasses()`: `document.legacy_url` becomes a Retour static redirect to the entry's live Craft URI, for pages genuinely written this run. Requires `nystudio107/craft-retour` installed AND enabled on the target site — it's never a composer dependency of this plugin (same reasoning as Hyper/SEOmatic above); its absence is a single run-level warning, not a per-page one. The destination is built with Craft's own trailing-slash URL form (`/about-us/`) to match target sites' `addTrailingSlashesToUrls: true` and Retour's literal (non-normalising) match — except a file-like last segment (`/roofing.html`), which never gets a trailing slash. The source is written as TWO Retour rows, both the trailing-slash and slash-less form (e.g. `/old-kitchens/` and `/old-kitchens`), because Craft doesn't canonicalise a slash-less inbound request before Retour's 404 handler sees it. See `RedirectService` and [import-pipeline.md](import-pipeline.md#pass-4--legacy-url-redirects).
- `queue` — `{pageBatchSize: int, postPassBatchSize: int, ttr: int, finaliseTtr: int, staleAfter: int}`, tuning the batched sync pipeline (see [import-pipeline.md](import-pipeline.md#the-job-chain--phase-by-phase)). Read by `SyncQueueConfig` (`src/helpers/SyncQueueConfig.php`) directly off `config/contentiq.php`'s `queue` sub-array — deliberately **not** merged through `ImportService`'s `array_replace_recursive` defaults above, since it's queue tuning, not ContentiQ block-mapping config. Defaults: `pageBatchSize` 20 (`ImportPagesJob`'s `BaseBatchedJob::$batchSize`), `postPassBatchSize` 50 (`PostPassJob`'s), `ttr` 300 seconds (`StageRunJob`/`ImportPagesJob`/`PostPassJob`), `finaliseTtr` 600 seconds (`FinaliseRunJob` — ack + globals + auto-lock + report all in one execution), `staleAfter` 600 seconds (how long a non-terminal run's `heartbeat` may go untouched before the CP status poller treats it as dead — see [cp-and-widget.md](cp-and-widget.md)).

## Runner requirements

Every job in the pipeline declares a `ttr` (`yii\queue\RetryableJobInterface::getTtr()`, sourced from `queue.ttr`/`queue.finaliseTtr` above) and is retryable up to 3 attempts — but which queue runner is actually driving the jobs still matters:

- **Production** should run a `craft queue/listen` daemon (or `queue/run` on a schedule short enough to keep up). Nothing in the pipeline itself starts a worker — a run sits queued until one picks it up, same as any other Craft queue job. Under a real daemon, Craft's own `RetryableJobInterface` handling re-executes a job whose reservation was lost (a deploy restart, an OOM kill) rather than silently dropping it, which is what made the old unbounded `SyncJob` unsafe to leave running.
- **Local dev** works without a daemon at all, via Craft's web-runner (`runQueueAutomatically`, the default) — a queue job gets a chance to execute at the end of any web request. This is safe with the batched pipeline specifically *because* each job execution is bounded by `BaseBatchedJob`'s own time/memory projection (or, for the two plain jobs, by their own `ttr`), so a single web-request-triggered execution reliably finishes (or cleanly stops at a batch boundary and re-queues itself) well inside a typical request timeout — the old monolithic `SyncJob` had no such bound and could run until php-fpm killed the request mid-sync.
- **If a site's php-fpm `request_terminate_timeout` is lower than the pipeline's default `ttr` (300s)** — common on shared hosting — lower `queue.ttr` (and `queue.finaliseTtr`) in `config/contentiq.php` to keep every batch's projected running time comfortably under the actual request budget, rather than relying on php-fpm's kill to double as the job boundary.
- **`php craft contentiq-importer/sync/run --wait` and `sync/resume <id> --wait`** (both exist) drive only the run they were invoked for, job by job, through `Craft::$app->getQueue()->executeJob($jobId)` (`SyncController::_wait()`) — not `queue/run`, which would drain everything else sitting in the queue table too. This is a CLI/CI convenience for driving one sync to completion synchronously (e.g. a deploy step, or a scripted first import) — it is **not** a substitute for a running worker. Every entry `saveElement()` call itself queues Craft's own follow-up jobs, independent of this plugin ("Pruning extra revisions", "Updating element slugs and URIs" — roughly 9 per page saved), and `--wait` never executes those, only this run's own `StageRunJob`/`ImportPagesJob`/`PostPassJob`/`FinaliseRunJob` chain. Those follow-up jobs still need `queue/listen` (or the web runner) picking them up separately, same as any other Craft install — a site relying on `--wait` alone, with no worker ever running otherwise, accumulates a growing backlog of unrun housekeeping jobs.

## When the API is unreachable or unconfigured

Every entry point that talks to the live API checks `contentiqUrl`/`apiKey` are both non-empty (after `App::parseEnv()`) before attempting a request, and fails with a plain "not configured" message rather than trying and getting a confusing network error. Beyond that, the two CP screens that make a live call degrade differently, not identically:

- **The Sync screen** (`CpController::actionSync()`) tries `fetchExport()` with a short timeout to build its tree preview; if the API is unconfigured or the call fails, it falls back to `_buildLocalOnlySyncTree()` — the pre-existing view built entirely from `contentiq_entry_syncs` rows, with a banner explaining the fallback (`src/controllers/CpController.php:660-678`). The screen is still usable, just without ContentiQ's live "New" rows.
- **The Mappings screen** (`actionMappings()`) falls back to whatever's already stored in `Settings::$collectionMappings` and renders with an error banner, rather than blocking the screen entirely (`src/controllers/CpController.php:92-105`).
- **The sidebar widget's single-entry Sync** and **the queued full Sync** both just fail the action outright with the API error surfaced to the user — there's no local-only fallback for an actual write, only for these two read-only preview screens.

## Malformed-response handling

Every GET goes through `_get()` (`src/services/ContentIQApiService.php:168`), which decodes the body and checks `json_last_error()`. A non-2xx response or a network failure is caught as `GuzzleException` and returned as `{success: false, error: ...}` — never thrown out to the caller. Two layers of "successfully decoded but still garbage" checks exist above that:

- `ackPages()` additionally requires the decoded body to be an array, not just valid JSON — a bare `"ok"` or `42` response would pass `json_last_error()` but fails this check and returns `'ContentiQ ack returned invalid JSON.'` (`src/services/ContentIQApiService.php:129`).
- `StageRunJob` does the same check on the export response before touching it (`is_array($decoded)`, `src/jobs/StageRunJob.php`) — a scalar body would otherwise reach `SyncPlanner::plan()` and throw a `TypeError` outside any per-page try/catch, failing the run at `staging` instead of at least staging the rest of the pages. `SyncPlanner::plan()` (`src/services/SyncPlanner.php`) then filters individual batch entries: any element of `pages[]` that isn't itself an array (or is missing `document.slug` and isn't the homepage) is planned as a `skipped_malformed` `contentiq_sync_pages` row instead, surfacing as a "malformed export entries" warning row in the sync report rather than silently dropping it or failing the whole run.

Nothing in this plugin retries a failed request automatically — a failed `fetchExport()` fails the whole run immediately at `staging` (`SyncRunService::fail()`); the user re-runs the sync, or resumes it via `sync/resume`/the CP Resume button once the underlying issue (e.g. ContentiQ being unreachable) is fixed.

## ContentiQ-side pairing

Not this repo's code, but worth knowing when debugging: ContentiQ's own sync model is whole-page replace, not merge — an unlocked page's entire content is overwritten by whatever the export currently contains, never diffed field-by-field. Structure locks on the ContentiQ side are per-run (armed by the ack call above), separate from this plugin's own per-entry `contentiq_entry_syncs.locked` column, which governs whether Craft-side import even attempts to write a given entry in the first place. The two lock mechanisms serve different purposes and neither implies the other.

## Related docs

- [README.md](README.md)
- [import-pipeline.md](import-pipeline.md)
- [block-mapping.md](block-mapping.md)
- [globals.md](globals.md)
- [assets.md](assets.md)
- [cp-and-widget.md](cp-and-widget.md)
