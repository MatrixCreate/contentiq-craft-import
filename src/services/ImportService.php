<?php

namespace matrixcreate\contentiqimporter\services;

use Craft;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\elements\Entry;
use craft\fields\ContentBlock;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\models\FieldLayout;
use matrixcreate\contentiqimporter\ContentIQImporter;
use matrixcreate\contentiqimporter\helpers\AssetFolderPath;
use matrixcreate\contentiqimporter\helpers\LinkHelper;
use matrixcreate\contentiqimporter\helpers\SharedCta;
use matrixcreate\contentiqimporter\helpers\Testimonials;
use matrixcreate\contentiqimporter\helpers\UnsortedFiles;
use matrixcreate\contentiqimporter\helpers\StructureOrder;
use Throwable;
use yii\base\Component;

/**
 * Orchestrates the full import pipeline for a single ContentIQ page.
 *
 * Pipeline (per page):
 *   1. Validate and parse the JSON structure.
 *   2. Resolve section and entry type from config.
 *   3. Find existing entry by slug (or create a new one).
 *   4. Set title from document.title.
 *   5. Populate SEO fields.
 *   6. Download and import images via ImageImportService.
 *   7. Walk blocks via MatrixBuilder → set contentBlocks Matrix field.
 *   8. Save directly to the entry (no draft).
 *   9. Return a result array for the controller to render.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.0.0
 */
class ImportService extends Component
{
    // Private Properties
    // =========================================================================

    /**
     * Resolved and merged config for the current run.
     *
     * @var array|null
     */
    private ?array $_config = null;

    /**
     * Resolved content_types routing map (defaults.php merged with project override).
     *
     * @var array<string, array>|null
     */
    private ?array $_contentTypesMap = null;

    /**
     * Whether a 'global'-source CTA block has already been resolved this run
     * — see beginRun()/_resolveGlobalCtaEntry(). The FIRST 'global' CTA block
     * that saves the shared entry, or that hits a run-invariant
     * configuration warning (globals locked, missing set/field/section),
     * claims the run; every subsequent one is a no-op discard. A block whose
     * own save fails does not claim it. Reset to false by
     * beginRun() — required because Craft services are singletons per PHP
     * process, and `craft queue/listen` executes many runs in one process.
     *
     * @var bool
     */
    private bool $_globalCtaResolvedThisRun = false;

    /**
     * Memoised id of the entry currently related through the global set's
     * `globalChooseCtaField` (see _getGlobalCtaEntryId()) — meaningful only
     * when $_globalCtaEntryIdLooked is true; null there means nothing is
     * currently related (not "not looked up yet").
     *
     * @var int|null
     */
    private ?int $_globalCtaEntryId = null;

    /**
     * Whether $_globalCtaEntryId has been looked up this run — see
     * _getGlobalCtaEntryId(). Reset to false by beginRun(); cleared again by
     * _resolveGlobalCtaEntry() immediately after it relates a new entry, so
     * a page processed later in the same run sees that entry's id rather
     * than a memo cached before it existed.
     *
     * @var bool
     */
    private bool $_globalCtaEntryIdLooked = false;

    /**
     * Memo of shared Call to Action lookups this run: shared_id => element id
     * (null = no live entry). A shared entry is looked up/written once per run
     * — see _sharedEntryId(), _resolveSharedHostBlock(). Reset by beginRun().
     *
     * @var array<string, int|null>
     */
    private array $_sharedCtaMemo = [];

    /**
     * Memo of every shared Call to Action element id (the protected set a
     * per-page or legacy-global CTA must never adopt or overwrite) — see
     * _sharedCtaEntryIds(). Null = not loaded this run. Reset by beginRun().
     *
     * @var int[]|null
     */
    private ?array $_sharedCtaIds = null;

    /**
     * Whether the "variable fields missing on the callToAction block" warning
     * has been raised this run (once per run, not per page). Reset by beginRun().
     *
     * @var bool
     */
    private bool $_variableFieldWarned = false;

    /**
     * Whether the "labelContent field missing on the actionButton entry type"
     * warning has been raised this run (once per run). Reset by beginRun().
     *
     * @var bool
     */
    private bool $_labelContentFieldWarned = false;

    /**
     * Dry-run bookkeeping so a dry run decides like a real run without
     * writing: shared ids it WOULD have created, and whether it already
     * claimed the global slot. Reset by beginRun().
     *
     * @var array<string, bool>
     */
    private array $_dryRunSharedCreated = [];

    private bool $_dryRunGlobalClaimed = false;

    // Public Methods
    // =========================================================================

    /**
     * Resets the per-run state that must never leak between imports — the
     * "first global CTA block wins" tracking (see
     * $_globalCtaResolvedThisRun/_resolveGlobalCtaEntry()) and the global
     * CTA entry id memo (see $_globalCtaEntryId/_getGlobalCtaEntryId()).
     * Craft services
     * are singletons per PHP process, and a `craft queue/listen` daemon
     * executes many SyncJobs (and every other entry point that ends up here
     * — CP upload, the sidebar widget, the CLI) in one process, so leftover
     * state from one run would silently poison the next. Call this once at
     * the start of every run, before any page is imported — see SyncJob::execute(),
     * CpController::actionPreview()/actionRunImport()/actionWidgetSync(), and
     * ImportController::actionImport().
     *
     * @return void
     */
    public function beginRun(): void
    {
        $this->_globalCtaResolvedThisRun = false;
        $this->_dryRunSharedCreated      = [];
        $this->_dryRunGlobalClaimed      = false;
        $this->_globalCtaEntryId         = null;
        $this->_globalCtaEntryIdLooked   = false;
        $this->_sharedCtaMemo            = [];
        $this->_sharedCtaIds             = null;
        $this->_variableFieldWarned      = false;
        $this->_labelContentFieldWarned  = false;
    }

    /**
     * Exports the run-scoped state that must survive a job boundary — just
     * the "first global CTA block wins" flag (see
     * $_globalCtaResolvedThisRun). ImportPagesJob persists this into
     * `run.state` at the end of every batch and restores it (via
     * {@see restoreRunState()}) at the start of the next, so the claim made
     * by a global CTA block on page 1 of batch 1 is still honoured by page 1
     * of batch 2 — without this, every batch after the first would let its
     * own first 'global' CTA block re-claim and rewrite the shared entry.
     *
     * $_globalCtaEntryId is deliberately NOT included here — it's a memo of
     * "what does the global set currently relate", cheap to recompute, and
     * recomputing it fresh every batch (rather than trusting a value carried
     * from an earlier batch) is exactly what lets a page processed later in
     * the run see an entry a global CTA block related earlier in the SAME
     * run. See CRAFT-IMPORT-QUEUE-SPEC.md §3.4.
     *
     * @return array{globalCtaClaimed: bool}
     */
    public function exportRunState(): array
    {
        return ['globalCtaClaimed' => $this->_globalCtaResolvedThisRun];
    }

    /**
     * Restores run-scoped state previously persisted by
     * {@see exportRunState()}.
     *
     * Must be called AFTER {@see beginRun()} — beginRun() unconditionally
     * resets $_globalCtaResolvedThisRun to false, which would otherwise
     * immediately discard whatever this method just restored.
     *
     * @param array $state A run's `state` blob (or the slice of it this
     *   method cares about) — an absent `globalCtaClaimed` key restores
     *   `false`, matching a run's very first batch.
     * @return void
     */
    public function restoreRunState(array $state): void
    {
        $this->_globalCtaResolvedThisRun = (bool)($state['globalCtaClaimed'] ?? false);
    }

    /**
     * Runs the full import pipeline for a single ContentIQ page export.
     *
     * Returns a result array consumed by ImportController for output rendering.
     *
     * Result shape:
     * {
     *   success:       bool,
     *   slug:          string,
     *   entryId:       int|null,
     *   entryFound:    bool,
     *   seoFieldCount: int,
     *   blocks:        [{type, fields[], skipped}],
     *   images:        [{filename, reused}],
     *   pageAssets:    {created: int, reused: int, relocated: int, failed: int},
     *   pageFiles:     {created: int, reused: int, relocated: int, failed: int},
     *   linkedAssets:  {created: int, reused: int, relocated: int, failed: int} (relocated is always 0),
     *   folders:       {created: int},
     *   warnings:      string[],
     *   error:         string|null,
     * }
     *
     * @param array $data    Decoded top-level JSON object for a single page.
     * @param bool  $dryRun  If true, validate and report without writing anything.
     * @param bool  $verbose Unused here — verbose block logging is in the controller.
     * @return array
     */
    public function importPage(array $data, bool $dryRun = false, bool $verbose = false): array
    {
        $result = $this->_emptyResult();

        // Every page says its own failures, whichever path imports it below.
        ContentIQImporter::$plugin->images->forgetFailureReports();

        // Drop any previous page's asset-link map so a stale one can never
        // reach a render on an early-return path.
        ContentIQImporter::$plugin->nodes->setAssetKeys([]);

        // ContentIQ's own top-level `warnings[]` — see _mergeProducerWarnings().
        // Applied first, before any validation/fatal-return branch below, so
        // it survives on every path out of this method (success, skip, or
        // fatal), on both dry runs and real runs.
        $result['warnings'] = $this->_mergeProducerWarnings($data, $result['warnings']);

        try {
            // -----------------------------------------------------------------------
            // 1. Resolve config (once per process — cached after first call).
            // -----------------------------------------------------------------------
            $config = $this->_getConfig();

            // DIFF-AWARE Matrix writes (see MatrixBuilder::build() docblock and
            // docs/block-mapping.md) — gated off by default,
            // see _getConfig()'s 'preserveBlockIdentity' default and comment.
            $preserveBlockIdentity = (bool)($config['preserveBlockIdentity'] ?? false);

            // -----------------------------------------------------------------------
            // 2. Validate JSON structure.
            //    An empty/whitespace-only slug is invalid for a normal page — a
            //    downstream ->slug('') matches Craft's *first* entry in the section
            //    (a falsy slug filter is dropped there), which would silently
            //    overwrite an arbitrary entry. Homepage is the one legitimate
            //    exception: it resolves by section (Single), not by slug, so an
            //    empty slug there is expected and allowed.
            // -----------------------------------------------------------------------
            $isHomepage = (bool)($data['document']['is_homepage'] ?? false);

            if (!$isHomepage && (!isset($data['document']['slug']) || trim((string)$data['document']['slug']) === '')) {
                return $this->_fatal($result, 'Missing or empty document.slug.');
            }

            $slug  = $data['document']['slug'] ?? '';
            $title = $data['document']['title'] ?? $slug;
            $result['slug']  = $slug;
            $result['title'] = $title;

            // Stable ContentIQ page id — threaded into _resolveCtaBlocks() below so
            // 'page'-source CTA identity can key on (page_id, block_id) instead of
            // title alone (see _resolveCtaEntry()).
            $pageId = isset($data['document']['id']) ? (int)$data['document']['id'] : null;

            // Threaded straight onto the result so runPostPasses()'s PASS 4
            // (RedirectService::sweep()) can read it back without re-fetching
            // the page — set once here, before the collection-child dispatch
            // below, so it covers that path too (_importCollectionChild()
            // receives this same $result array).
            $result['legacyUrl'] = $data['document']['legacy_url'] ?? null;

            // -----------------------------------------------------------------------
            // 2a. Collection children carry a content_type and a raw `content` field
            //     instead of a blocks array. Route them to their configured section
            //     and import via a separate, simpler path. (Collection parents are
            //     excluded server-side and never reach the importer.)
            // -----------------------------------------------------------------------
            $contentType = $data['document']['content_type'] ?? null;

            // A Call to Action page is its own thing: ahead of getContentTypeRoute()/
            // Mappings, never the generic page/Matrix path.
            if ($contentType === SharedCta::CONTENT_TYPE) {
                return $this->_importSharedCtaPage($data, $config, $dryRun, $result);
            }

            // A Testimonials page is fixed-route too: it wins over any Mappings
            // row for `testimonials`, and _importCollectionChild() is never reached.
            if ($contentType === Testimonials::CONTENT_TYPE) {
                return $this->_importTestimonialPage($data, $config, $dryRun, $result);
            }

            if ($contentType !== null) {
                return $this->_importCollectionChild($data, $contentType, $config, $dryRun, $result);
            }

            // -----------------------------------------------------------------------
            // 3. Resolve section and entry type.
            // -----------------------------------------------------------------------
            if ($isHomepage) {
                $sectionHandle   = $config['homepageSection'] ?? 'homepage';
                $entryTypeHandle = $config['homepageEntryType'] ?? 'homepage';
            } else {
                $sectionHandle   = $config['section'] ?? 'pages';
                $entryTypeHandle = $config['entryType'] ?? 'pages';
            }

            $section = Craft::$app->entries->getSectionByHandle($sectionHandle);
            if ($section === null) {
                return $this->_fatal($result, "Section '{$sectionHandle}' not found in Craft. Check config/contentiq.php.");
            }

            $entryType = Craft::$app->entries->getEntryTypeByHandle($entryTypeHandle);
            if ($entryType === null) {
                return $this->_fatal($result, "Entry type '{$entryTypeHandle}' not found in Craft. Check config/contentiq.php.");
            }

            // -----------------------------------------------------------------------
            // 4. Prepare ImageImportService (resolves images + documents
            //    volume/folder once) and file this page's assets[]/files[] —
            //    independent of any Matrix/hero/SEO/card field, so it runs
            //    even for a page whose blocks[] is empty/unmappable. Network
            //    I/O like every other image step, so it runs before the DB
            //    transaction further down.
            // -----------------------------------------------------------------------
            $assetTargets = $this->_preparePageAssetTargets($data, $config, $dryRun);

            // Empty per-page folders first, so asset filing below finds them.
            $this->_ensurePageFolders($data, $assetTargets, $dryRun, $result);

            $this->_setGalleryFolders($data, $assetTargets);
            $pageAssetsResult     = $this->_importPageAssets($data, $assetTargets, $dryRun);
            $result['pageAssets'] = $pageAssetsResult['pageAssets'];
            $result['pageFiles']  = $pageAssetsResult['pageFiles'];
            $result['linkedAssets'] = $pageAssetsResult['linkedAssets'];
            $result['warnings']   = array_merge($result['warnings'], $pageAssetsResult['warnings']);

            // Key → Craft asset id for every render path (link marks, buttons).
            // Empty on a dry run, so asset links fall back to their href.
            ContentIQImporter::$plugin->nodes->setAssetKeys($pageAssetsResult['assetIds']);

            // -----------------------------------------------------------------------
            // 5. Prepare MatrixBuilder (builds merged mapping once).
            // -----------------------------------------------------------------------
            ContentIQImporter::$plugin->matrixBuilder->prepare($config);

            // -----------------------------------------------------------------------
            // 6. Find existing entry (Singles always exist; Structures match by slug).
            //    Delegates to findExistingEntry() — the single resolution path also
            //    used by SyncJob's lock check, so the two never disagree about which
            //    entry a page maps to. Resolved here (moved up from its previous spot
            //    after SEO/card/hero resolution) because DIFF-AWARE block identity
            //    (step 6a, below) needs the owner entry id before MatrixBuilder runs.
            // -----------------------------------------------------------------------
            $existing = $this->findExistingEntry($data);

            if ($existing !== null) {
                $result['entryFound'] = true;
                $result['entryId']    = $existing->id;
            }

            // -----------------------------------------------------------------------
            // 6a. DIFF-AWARE Matrix writes: preload this owner's existing top-level
            //     block map (payload block id => nested element id) so build() can
            //     reuse unchanged blocks' element ids instead of always recreating
            //     them. Empty unless preserveBlockIdentity is on and the entry
            //     already exists — an empty map makes build() behave exactly as it
            //     did before this feature existed (see MatrixBuilder::build()).
            // -----------------------------------------------------------------------
            $existingBlockMap = ($preserveBlockIdentity && $existing !== null)
                ? $this->_loadBlockSyncMap($existing->id)
                : [];

            // -----------------------------------------------------------------------
            // 7. Build Matrix field data from blocks.
            //    Hero blocks are handled separately (entry.hero field, not contentBlocks).
            // -----------------------------------------------------------------------
            $blocks = $data['blocks'] ?? [];

            // Extract hero block before passing to MatrixBuilder.
            // CTA blocks pass through MatrixBuilder (it skips them with a report)
            // and are resolved separately after the entry is available.
            $heroBlock     = null;
            $ctaBlocks     = [];
            $contentBlocks = [];
            foreach ($blocks as $block) {
                $blockType = $block['type'] ?? '';
                if ($blockType === 'hero') {
                    $heroBlock = $block;
                } else {
                    if ($blockType === 'call_to_action') {
                        $ctaBlocks[] = $block;
                    }
                    $contentBlocks[] = $block;
                }
            }

            // Collect block notes (page note first) for the sidebar widget.
            $result['blockNotes'] = implode("\n\n", $this->_collectNoteLines($data, $blocks));

            // R9 (Image Gallery folder mode, docs/assets.md) — protect this
            // page's folder-mode gallery folder(s) from the sitemap
            // relocation a shared block image (hero/card/text_and_media)
            // would otherwise be subject to below. Computed AFTER step 4's
            // _importPageAssets() so a gallery's own assets[] have already
            // created its folder, and BEFORE build() so every block image
            // resolved by it honours the protection.
            ContentIQImporter::$plugin->images->setProtectedFolderIds(
                $this->_resolveProtectedGalleryFolderIds($blocks, $assetTargets['pageFolder'], $assetTargets['isSitemap'], $dryRun),
            );

            $built = ContentIQImporter::$plugin->matrixBuilder->build($contentBlocks, $dryRun, $slug, $existingBlockMap, $this->_pageNotes($data), $pageId);

            $result['blocks']      = $built['blockReport'];
            $result['images']      = $built['imageReport'];
            $result['cardRefs']    = $built['cardRefs'] ?? [];  // Deferred card refs for SyncJob pass 2
            $result['warnings']    = array_merge($result['warnings'], $built['warnings'] ?? []);

            // -----------------------------------------------------------------------
            // 8. Resolve SEO field values, card fields, and hero field.
            //    SEO is only built (and later merged) when the payload actually
            //    carries SEO data — an absent `seo` key must leave an editor's
            //    hand-tuned SEO alone, never blank it out. Mirrors the
            //    collection-child path below (_importCollectionChild).
            // -----------------------------------------------------------------------
            $seoValues = [];

            if (!empty($data['seo'])) {
                $seoValues    = $this->_resolveSeoFields($data['seo'], $config, $dryRun, $result);
                $seoPopulated = array_filter($seoValues, fn($v) => $v !== '' && $v !== null && $v !== []);
                $result['seoFieldCount'] = count($seoPopulated);
            }

            $cardValues = $this->_resolveCardFields($data['document']['card'] ?? null, $dryRun, $result);

            // Both pages and homepage use the same hero ContentBlock field.
            $heroData = $heroBlock !== null
                ? $this->_buildHeroField($heroBlock, $dryRun, $entryType->getFieldLayout(), $result, $config)
                : null;

            // -----------------------------------------------------------------------
            // 9. Dry run — stop before any writes.
            // -----------------------------------------------------------------------
            if ($dryRun) {
                // Shared-host decisions are reported like a real run, with no
                // writes (amendment 7) — see _resolveCtaBlocks().
                $dryMatrix      = [];
                $dryConsumption = [];
                $this->_resolveCtaBlocks($dryMatrix, $dryConsumption, $ctaBlocks, $result, true, $pageId);

                $result['success'] = true;

                return $result;
            }

            // -----------------------------------------------------------------------
            // 10. Resolve CTA blocks. Each one routes by its ContentIQ
            //     fields.source label (see _ctaSource()):
            //       'page'   → unchanged: create/update a per-page
            //                  callToActionEntry, patch its id into the
            //                  matrixData placeholder.
            //       'global' → the placeholder is dropped entirely (no inline
            //                  block); the shared entry itself is written by
            //                  _resolveGlobalCtaEntry(), gated on globals
            //                  consent — see docs/globals.md.
            //     callToAction.showGlobalCallToAction is queued below as
            //     a tri-state decision (see _resolveCtaBlocks()'s return
            //     value): ON when ≥1 block routed 'global'; OFF when only
            //     'page'-routed blocks were found; untouched when there were
            //     no CTA blocks at all.
            // -----------------------------------------------------------------------
            $matrixData           = $built['matrixData'];
            $blockKeyConsumption  = $built['blockKeyConsumption'] ?? [];
            // Text block CTA buttons queued for CKEditor nested-entry
            // creation once the owner saves — see step 11c below and
            // _writeNestedActionButtons(). Never touched by
            // _resolveCtaBlocks()'s $matrixData/$blockKeyConsumption pruning
            // (CTA placeholder keys and Text block keys never collide).
            $pendingNestedButtons = $built['pendingNestedButtons'] ?? [];

            $footerGlobalCtaIntent = $this->_resolveCtaBlocks(
                $matrixData,
                $blockKeyConsumption,
                $ctaBlocks,
                $result,
                $dryRun,
                $pageId,
            );

            // Every block, hero, card, SEO and CTA image is in: old copies of
            // replaced files leave the page's gallery folders.
            // Kept apart too: the sidebar sync shows these.
            $result['galleryWarnings'] = ContentIQImporter::$plugin->images->moveReplacedFromProtectedFolders($dryRun);
            $result['warnings']        = array_merge($result['warnings'], $result['galleryWarnings']);

            // -----------------------------------------------------------------------
            // 11. Build the complete field values array.
            // -----------------------------------------------------------------------
            $matrixHandle = $config['matrixField'] ?? 'contentBlocks';

            $fieldValues = array_merge(
                [$matrixHandle => $matrixData],
                $heroData ?? [],
                $cardValues,
                $seoValues,
                $footerGlobalCtaIntent !== null
                    ? ($this->_buildFooterGlobalCtaField($entryType->getFieldLayout(), $config, $result, $footerGlobalCtaIntent) ?? [])
                    : [],
            );

            // -----------------------------------------------------------------------
            // 11a/11b. Save the resolved entry — wrapped in a DB transaction so a
            //          throw (or a validation failure) mid-write leaves the entry
            //          untouched rather than half-updated. Scoped tightly to this
            //          single page's own save: image downloads for SEO/hero/card/
            //          CTA fields already happened above (steps 7-10), outside the
            //          transaction, since they're slow network I/O rather than DB
            //          writes. An explicit save failure rolls back and returns the
            //          normal fatal result; an unexpected throw rolls back and
            //          rethrows to the outer catch below, which already converts
            //          any throw into that same fatal shape.
            // -----------------------------------------------------------------------
            $transaction = Craft::$app->getDb()->beginTransaction();

            try {
                // 11a. Existing entry → overwrite content directly.
                if ($existing !== null) {
                    $filteredValues = $this->_filterToValidFields($fieldValues, $existing->getFieldLayout(), $result);

                    // 2d. Empty-matrix guard: a page whose blocks array is missing/
                    // empty (or whose blocks were all unknown types) must never
                    // silently wipe existing content. Omit the matrix handle
                    // (leaving current blocks in place) when the built matrix is
                    // empty AND the existing entry actually has blocks today.
                    $matrixHandleOmitted = false;

                    if (empty($matrixData) && array_key_exists($matrixHandle, $filteredValues)) {
                        $hasExistingBlocks = $existing->getFieldValue($matrixHandle)->status(null)->exists();

                        if ($hasExistingBlocks) {
                            unset($filteredValues[$matrixHandle]);
                            $matrixHandleOmitted = true;
                            $result['warnings'][] = 'Page had no importable blocks — existing content blocks were preserved.';
                        }
                    }

                    // Sweep stale nested `actionButtons` entries BEFORE this
                    // write replaces $existing's Matrix — craft\ckeditor\Field
                    // never cleans these up on its own (see the method's
                    // docblock), so a Text block about to be soft-deleted by
                    // this save would otherwise leave its action-button
                    // entries live and orphaned. Skipped when the
                    // empty-matrix guard above left the current blocks
                    // untouched — nothing is being replaced, so there's
                    // nothing to sweep.
                    if (!$matrixHandleOmitted) {
                        $this->_deleteStaleNestedActionButtons($existing, $matrixHandle, $config, $result);
                    }

                    $result['seoFieldCount'] = $this->_countSeoFields($filteredValues, $config);

                    if (!$isHomepage) {
                        $existing->title = $title;
                    }
                    $this->_applyPostDate($existing, $data, (bool)($config['postDate']['pages'] ?? true), $result);
                    $existing->setFieldValues($filteredValues);

                    if (!Craft::$app->getElements()->saveElement($existing, false)) {
                        $errors = implode(', ', $existing->getFirstErrors());
                        $transaction->rollBack();

                        return $this->_fatal($result, "Failed to save entry: {$errors}");
                    }

                    $transaction->commit();

                    // Text block CTA buttons queued as CKEditor nested
                    // `actionButtons` entries — only possible now that
                    // $existing has a real saved id (see _writeNestedActionButtons()
                    // and docs/block-mapping.md "Text blocks — nested action
                    // buttons"). Its own try/catch isolation means a failure
                    // here can't fail this page — see the method's docblock.
                    $this->_writeNestedActionButtons($existing, $pendingNestedButtons, $blockKeyConsumption, $matrixHandle, $result);

                    // DIFF-AWARE Matrix writes: record the block map for the NEXT
                    // sync now that this save succeeded. Skipped when the
                    // empty-matrix guard above left existing blocks untouched —
                    // nothing changed, so the previously recorded map is still
                    // accurate. Bookkeeping only — a failure here can't fail this
                    // page (see _recordBlockSyncMap()).
                    if ($preserveBlockIdentity && !$matrixHandleOmitted) {
                        $this->_recordBlockSyncMap($existing, $blockKeyConsumption, $matrixHandle);
                    }

                    ContentIQImporter::$plugin->images->addRunEntry((int)$existing->id);

                    $result['entryId'] = $existing->id;
                    $result['success'] = true;

                    return $result;
                }

                // 11b. No existing entry → create and publish directly.
                $entry = new Entry();
                $entry->sectionId = $section->id;
                $entry->typeId    = $entryType->id;
                $entry->siteId    = Craft::$app->getSites()->getPrimarySite()->id;
                $entry->title     = $title;
                $entry->slug      = $slug;
                $this->_applyPostDate($entry, $data, (bool)($config['postDate']['pages'] ?? true), $result);

                $filteredValues = $this->_filterToValidFields($fieldValues, $entryType->getFieldLayout(), $result);
                $result['seoFieldCount'] = $this->_countSeoFields($filteredValues, $config);

                $entry->setFieldValues($filteredValues);

                $saved = Craft::$app->getElements()->saveElement($entry, false);

                if (!$saved) {
                    $errors = implode(', ', $entry->getFirstErrors());
                    $this->_logNestedErrors($entry);
                    $transaction->rollBack();

                    return $this->_fatal($result, "Failed to save entry: {$errors}");
                }

                $transaction->commit();
            } catch (Throwable $e) {
                $transaction->rollBack();
                throw $e;
            }

            // Text block CTA buttons queued as CKEditor nested `actionButtons`
            // entries — see the matching call in the existing-entry branch
            // above and _writeNestedActionButtons()'s docblock.
            $this->_writeNestedActionButtons($entry, $pendingNestedButtons, $blockKeyConsumption, $matrixHandle, $result);

            // DIFF-AWARE Matrix writes: a brand-new entry has no prior block map
            // to preserve, but recording one now lets the SECOND sync reuse these
            // blocks' identities. Bookkeeping only — see _recordBlockSyncMap().
            if ($preserveBlockIdentity) {
                $this->_recordBlockSyncMap($entry, $blockKeyConsumption, $matrixHandle);
            }

            ContentIQImporter::$plugin->images->addRunEntry((int)$entry->id);

            $result['entryId'] = $entry->id;
            $result['success'] = true;
        } catch (Throwable $e) {
            Craft::error("ContentIQImporter exception: " . $e->getMessage() . "\n" . $e->getTraceAsString(), __METHOD__);

            return $this->_fatal($result, 'Exception: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * Resolves the existing Craft entry a ContentIQ page maps to, if any.
     *
     * The single source of truth for "which entry does this page correspond
     * to" — used by importPage() itself (both the standard page/homepage
     * branch and the collection-child branch) and by SyncJob's lock check, so
     * a lock is never bypassed just because the lookup used to find the
     * candidate entry disagreed with the lookup import actually uses.
     *
     * Resolution order:
     *   0. document.id (the stable ContentIQ page id) → contentiq_page_id
     *      mapping in contentiq_entry_syncs. Checked first so a page whose
     *      slug was renamed (in ContentIQ or in Craft) still resolves to its
     *      existing entry instead of missing the slug lookup below and
     *      creating a duplicate. No mapping row, or a mapped element that no
     *      longer exists/was trashed, falls through to the steps below.
     *   1. document.content_type `testimonials` → slug lookup pinned to the
     *      `testimonials` section (the fixed route; Mappings never applies).
     *      Any other content_type set → route via getContentTypeRoute(); section
     *      + slug lookup in the routed section. An unmapped content_type (no
     *      route) has nothing to look up — returns null (the page is skipped
     *      by _importCollectionChild() regardless).
     *   2. document.is_homepage → section-only lookup of the homepage Single
     *      (section from config['homepageSection'] ?? 'homepage'). Singles
     *      always have exactly one entry, so no slug is involved.
     *   3. Otherwise → pages section (config['section'] ?? 'pages') + slug.
     *
     * An empty/whitespace-only slug never drives steps 1 or 3 — Craft drops a
     * falsy ->slug() filter and would match the section's first entry instead
     * of "no match". Those steps return null instead (step 0's id mapping and
     * step 2's homepage lookup don't depend on slug, so they still run).
     * importPage() separately rejects an empty slug outright for non-homepage
     * pages before any write; this guard covers the other caller — SyncJob's
     * pre-import lock check — which calls findExistingEntry() directly.
     *
     * No slug translation is applied — importPage() itself does not apply
     * any slugMap/reverse-slug translation to document.slug, so this doesn't
     * either (slugMap is only used by the sidebar widget when calling the
     * ContentIQ API, not for Craft-side entry lookups).
     *
     * @param array $pageData Decoded top-level JSON object for a single page.
     * @return \craft\elements\Entry|null
     */
    public function findExistingEntry(array $pageData): ?Entry
    {
        $config      = $this->_getConfig();
        $slug        = $pageData['document']['slug'] ?? '';
        $isHomepage  = (bool)($pageData['document']['is_homepage'] ?? false);
        $contentType = $pageData['document']['content_type'] ?? null;

        // A Call to Action page resolves ONLY through contentiq_shared_cta_syncs
        // (one identity, shared with the host create-if-missing path) — never
        // by page id, slug or Mappings.
        if ($contentType === SharedCta::CONTENT_TYPE) {
            $sharedId = SharedCta::sharedIdForPage($pageData);
            $entryId  = $sharedId !== null ? $this->_sharedEntryId($sharedId) : null;

            return $entryId !== null ? Entry::find()->id($entryId)->status(null)->one() : null;
        }

        // 0. Stable page id → element_id mapping (contentiq_entry_syncs).
        //    Takes priority over every slug-based lookup below.
        $pageId = isset($pageData['document']['id']) ? (int)$pageData['document']['id'] : null;

        if ($pageId !== null && $pageId > 0) {
            $mappedElementId = (new Query())
                ->select(['element_id'])
                ->from('{{%contentiq_entry_syncs}}')
                ->where(['contentiq_page_id' => $pageId])
                ->scalar();

            // Query::scalar() returns false when no row matches.
            if ($mappedElementId !== false) {
                $mapped = Entry::find()
                    ->id((int)$mappedElementId)
                    ->status(null)
                    ->one();

                // A live (non-trashed) entry wins outright. Otherwise — the
                // mapping row is stale (element hard-deleted or trashed) —
                // fall through to the content_type/homepage/slug resolution.
                if ($mapped !== null) {
                    return $mapped;
                }
            }
        }

        $slugIsBlank = trim((string)$slug) === '';

        // A Testimonials page is pinned to its own section whatever Mappings
        // says; step 0 above is what adopts an entry the old generic collection
        // import created for the same page id.
        if ($contentType === Testimonials::CONTENT_TYPE) {
            if ($slugIsBlank) {
                return null;
            }

            return Entry::find()
                ->section(Testimonials::SECTION_HANDLE)
                ->slug(Db::escapeParam((string)$slug))
                ->status(null)
                ->one();
        }

        if ($contentType !== null) {
            $route = $this->getContentTypeRoute($contentType);

            if ($route === null || $slugIsBlank) {
                return null;
            }

            return Entry::find()
                ->section($route['section'])
                ->slug(Db::escapeParam((string)$slug))
                ->status(null)
                ->one();
        }

        if ($isHomepage) {
            $sectionHandle = $config['homepageSection'] ?? 'homepage';

            return Entry::find()
                ->section($sectionHandle)
                ->status(null)
                ->one();
        }

        if ($slugIsBlank) {
            return null;
        }

        $sectionHandle = $config['section'] ?? 'pages';

        return Entry::find()
            ->section($sectionHandle)
            ->slug(Db::escapeParam((string)$slug))
            ->status(null)
            ->one();
    }

    /**
     * The entries this export matches that have no sync row. The run skips
     * them as locked without ever writing a row, so their galleries are
     * protected like a locked page's for the whole run. Resolve before the
     * first page is filed, so the order of the pages makes no difference.
     *
     * One query for the sync rows and one for the entries they name; then
     * findExistingEntry() only for pages not mapped to a live entry.
     *
     * @param array $pages Page payloads; anything else is ignored.
     * @return int[]
     */
    public function unsyncedMatchedEntryIds(array $pages): array
    {
        $rows     = (new Query())->select(['element_id', 'contentiq_page_id'])->from('{{%contentiq_entry_syncs}}')->all();
        $elements = array_map('intval', array_column($rows, 'element_id'));
        $synced   = array_fill_keys($elements, true);
        $live     = $elements === [] ? [] : array_fill_keys(array_map('intval', Entry::find()->id($elements)->status(null)->ids()), true);
        $mapped   = [];

        foreach ($rows as $row) {
            if (($row['contentiq_page_id'] ?? null) !== null && isset($live[(int)$row['element_id']])) {
                $mapped[(int)$row['contentiq_page_id']] = true;
            }
        }

        $held = [];

        foreach ($pages as $page) {
            if (!is_array($page)) {
                continue;
            }

            // Each on its own: a malformed page fails by itself when its turn
            // comes, never the run here.
            try {
                // A Call to Action page resolves by its shared id, never by page id.
                $byId = ($page['document']['content_type'] ?? null) !== SharedCta::CONTENT_TYPE;

                if ($byId && isset($mapped[(int)($page['document']['id'] ?? 0)])) {
                    continue;
                }

                $entry = $this->findExistingEntry($page);
            } catch (Throwable $e) {
                Craft::warning('ContentIQImporter: could not match a page to an entry: ' . $e->getMessage(), __METHOD__);
                continue;
            }

            if ($entry !== null && !isset($synced[(int)$entry->id])) {
                $held[(int)$entry->id] = true;
            }
        }

        return array_keys($held);
    }

    /**
     * Resolves the Craft routing config for a ContentIQ content_type slug.
     *
     * Returns ['section' => ..., 'entryType' => ..., 'contentField' => ...] when the
     * slug is mapped, or null when the slug is null or has no mapping. Used by both
     * importPage() (routing) and SyncJob (section-aware lock check / skipping
     * structure positioning for collection children).
     *
     * @param string|null $contentType
     * @return array{section: string, entryType: string, contentField: string, headingField?: ?string, blocksField?: ?string}|null
     */
    public function getContentTypeRoute(?string $contentType): ?array
    {
        if ($contentType === null) {
            return null;
        }

        return $this->_getContentTypesMap()[$contentType] ?? null;
    }

    /**
     * Returns the full resolved content_types routing map (defaults.php merged
     * with the project config override).
     *
     * Used by the sync screen to enumerate every collection section so its
     * entries can be listed alongside Pages.
     *
     * @return array<string, array{section: string, entryType: string, contentField: string}>
     */
    public function getContentTypesMap(): array
    {
        return $this->_getContentTypesMap();
    }

    /**
     * Runs the three deferred passes every import entry point needs after its
     * page loop finishes and before ack/auto-lock: PASS 2 (card references,
     * {@see resolveCardReferences()}), PASS 3 (the link sweep,
     * {@see \matrixcreate\contentiqimporter\services\LinkSweepService::sweep()}),
     * and PASS 4 (legacy-URL redirects,
     * {@see \matrixcreate\contentiqimporter\services\RedirectService::sweep()}).
     * This is the entry point callers should use — call `resolveCardReferences()`
     * directly only from tests that stub the plugin container.
     *
     * PASS 3 and PASS 4 only ever consider elements genuinely written THIS
     * run ({@see _writtenPages()}) — never a locked/skipped/deselected page,
     * and never a page from an earlier run.
     *
     * @param array $allCardRefs   Deferred ref sets keyed by entryId; passed straight
     *                             through to resolveCardReferences() — see its docblock.
     * @param array $slugToEntryId In-run slug→entry ID map from pass 1.
     * @param array $pageResults   This run's per-page result rows (the same shape
     *                             importPage() returns, plus the skip flags and
     *                             contentiqPageId each caller already threads through) —
     *                             used only to derive the "genuinely written" set.
     * @param bool  $dryRun        If true, resolve and warn but write nothing.
     * @return array<int, string[]> Warnings keyed by owner entry ID.
     */
    public function runPostPasses(array $allCardRefs, array $slugToEntryId, array $pageResults, bool $dryRun = false): array
    {
        $warnings = $this->resolveCardReferences($allCardRefs, $slugToEntryId, $dryRun);

        $merge = static function (array &$into, array $additions): void {
            foreach ($additions as $entryId => $entryWarnings) {
                if (!isset($into[$entryId])) {
                    $into[$entryId] = [];
                }

                array_push($into[$entryId], ...$entryWarnings);
            }
        };

        $written = $this->_writtenPages($pageResults);

        $linkWarnings = ContentIQImporter::$plugin->linkSweep->sweep(
            $written['entryIds'],
            $written['pageIds'],
            $dryRun,
        );
        $merge($warnings, $linkWarnings);

        $redirectWarnings = ContentIQImporter::$plugin->redirects->sweep(
            $written['legacyUrls'],
            $dryRun,
        );
        $merge($warnings, $redirectWarnings);

        return $warnings;
    }

    /**
     * PASS 2: Resolves deferred card references in entryCards blocks.
     *
     * After all pages in a run are imported (so the slug→entry ID map is
     * complete), each deferred ref set recorded by MatrixBuilder is applied to
     * its block:
     *   - pages: populate the block's `entries` relation in order (a single ref
     *     is written the same way — the template expands a single selected
     *     parent to its children; the old nested `card` row is gone).
     *   - children (arbitrary parent): `entries` = [parent] — the template's
     *     single-entry expansion renders the parent's children. If the parent
     *     cannot be resolved (not in the batch, not in Craft), fall back to
     *     cards parsed from the block's own intro prose — standalone Cards
     *     entries (same writer as detected mode, keyed by the ref set's
     *     pageId/blockId), or nested manual cards on installs with no Cards
     *     section. A resolved parent prunes any earlier fallback cards.
     *   - children (parent == host page): nothing deferred (useChildPages set
     *     in pass 1).
     *
     * Blocks are located by blockIndex — the 0-based position among the matrix
     * blocks MatrixBuilder emitted, which matches the saved contentBlocks order.
     * Nested matrix blocks are elements, so each modified block is saved
     * directly; the owner entry is never re-saved.
     *
     * Shared by every import entry point (SyncJob, CLI import, CP upload) —
     * but callers should go through {@see runPostPasses()} rather than call
     * this directly, so PASS 3's link sweep always runs alongside it.
     *
     * @param array $allCardRefs   Deferred ref sets keyed by entryId; each value is a LIST
     *                             of {blockIndex, mode, refs?|parent?, intro?, pageId?, blockId?}.
     * @param array $slugToEntryId In-run slug→entry ID map from pass 1.
     * @param bool  $dryRun        If true, resolve and warn but write nothing.
     * @return array<int, string[]> Warnings keyed by owner entry ID.
     */
    public function resolveCardReferences(array $allCardRefs, array $slugToEntryId, bool $dryRun = false): array
    {
        $config        = Craft::$app->config->getConfigFromFile('contentiq');
        $sectionHandle = $config['section'] ?? 'pages';

        // Resolve a page slug to an entry ID: in-run map first, then DB fallback.
        $resolve = function (string $slug) use ($slugToEntryId, $sectionHandle): ?int {
            if (isset($slugToEntryId[$slug])) {
                return $slugToEntryId[$slug];
            }

            return Entry::find()
                ->section($sectionHandle)
                ->slug(Db::escapeParam($slug))
                ->status(null)
                ->one()?->id;
        };

        $warningsByEntry = [];

        foreach ($allCardRefs as $entryId => $refSets) {
            $warn = function (string $message) use (&$warningsByEntry, $entryId): void {
                $warningsByEntry[$entryId][] = $message;
            };

            $entry = Entry::find()->id($entryId)->status(null)->one();
            if (!$entry) {
                continue;
            }

            // Ordered nested blocks — positions match MatrixBuilder's emitted order.
            $blocks = $entry->getFieldValue('contentBlocks')->status(null)->all();

            foreach ($refSets as $refSet) {
                $blockIndex = $refSet['blockIndex'] ?? null;
                $block      = $blockIndex !== null ? ($blocks[$blockIndex] ?? null) : null;

                if (!$block || $block->getType()->handle !== 'entryCards') {
                    $warn('Cards block at position '
                        . var_export($blockIndex, true) . ' not found — card references skipped.');
                    continue;
                }

                $mode  = $refSet['mode'] ?? '';
                $dirty = false;

                // Standalone-card identity (set by MatrixBuilder::build() when
                // the page id was known) and whether this install writes
                // standalone cards at all.
                $pageId           = (int)($refSet['pageId'] ?? 0);
                $cardBlockId      = isset($refSet['blockId']) ? (string)$refSet['blockId'] : null;
                $standaloneActive = ContentIQImporter::$plugin->matrixBuilder->standaloneCardsActive(false);
                $standaloneCfg    = $standaloneActive ? ContentIQImporter::$plugin->matrixBuilder->getStandaloneCardsConfig() : [];

                if ($mode === 'pages') {
                    $entryIds = [];

                    foreach ($refSet['refs'] ?? [] as $ref) {
                        $slug = $ref['slug'] ?? '';
                        if ($slug === '') {
                            continue;
                        }

                        $resolvedId = $resolve($slug);
                        if ($resolvedId !== null) {
                            $entryIds[] = $resolvedId;
                        } else {
                            $warn("Card reference slug '{$slug}' not found — card skipped.");
                        }
                    }

                    $block->setFieldValue('entries', $entryIds);
                    $dirty = true;
                } elseif ($mode === 'children') {
                    $slug = $refSet['parent']['slug'] ?? '';
                    if ($slug === '') {
                        // Host-page children — useChildPages was set in pass 1,
                        // which also pruned any standalone cards this block owned.
                        continue;
                    }

                    $parentEntryId = $resolve($slug);
                    if ($parentEntryId !== null) {
                        $block->setFieldValue('entries', [$parentEntryId]);
                        $dirty = true;

                        // An earlier sync may have written prose-fallback
                        // standalone cards for this block; the parent resolves
                        // now, so they are stale.
                        if ($standaloneActive && $pageId > 0 && $cardBlockId !== null) {
                            $pruned = ContentIQImporter::$plugin->cards->pruneBlock($pageId, $cardBlockId, 0, $standaloneCfg, $dryRun);
                            foreach ($pruned['warnings'] as $w) {
                                $warn($w);
                            }
                            if ($dryRun && $pruned['deleted'] > 0) {
                                $warn("Cards block '{$cardBlockId}' (dry run): would delete {$pruned['deleted']} stale fallback card(s).");
                            }
                        }
                    } else {
                        // Parent page isn't in this run or in Craft (not exported
                        // yet). Fall back to manual cards parsed from the block's
                        // own prose so it renders real cards instead of nothing.
                        // The next sync rebuilds the block in automatic mode, so
                        // the fallback self-heals once the parent is exported.
                        if ($standaloneActive && $pageId > 0 && $cardBlockId !== null) {
                            // Same standalone writer as detected mode.
                            $fallback = ContentIQImporter::$plugin->matrixBuilder
                                ->buildChildrenFallbackCardSpecs($refSet['intro'] ?? []);

                            if ($fallback['cardCount'] > 0) {
                                $sync = ContentIQImporter::$plugin->cards
                                    ->sync($pageId, $cardBlockId, $fallback['specs'], $standaloneCfg, $dryRun);
                                foreach ($sync['warnings'] as $w) {
                                    $warn($w);
                                }

                                $blockFields = ContentIQImporter::$plugin->matrixBuilder->standaloneBlockFields($sync['ids']);
                                foreach ($blockFields['warnings'] as $w) {
                                    $warn($w);
                                }
                                foreach ($blockFields['fields'] as $handle => $value) {
                                    $block->setFieldValue($handle, $value);
                                }
                                $block->setFieldValue('richText', $fallback['introHtml']);
                                // Clear legacy nested rows (emit [], never omit) — only if the field exists.
                                if ($block->getFieldLayout()?->getFieldByHandle('entryCards') !== null) {
                                    $block->setFieldValue('entryCards', []);
                                }
                                $dirty = true;

                                $warn(($dryRun ? '(dry run) would write' : 'Wrote')
                                    . " standalone cards from the block content because children parent slug '{$slug}' was not found: "
                                    . "{$sync['created']} created, {$sync['updated']} updated, {$sync['deleted']} deleted. "
                                    . "Unlock and re-sync after '{$slug}' is exported to switch to automatic child cards.");
                            } else {
                                // No repeating card pattern: drop any earlier fallback cards.
                                $pruned = ContentIQImporter::$plugin->cards
                                    ->pruneBlock($pageId, $cardBlockId, 0, $standaloneCfg, $dryRun);
                                foreach ($pruned['warnings'] as $w) {
                                    $warn($w);
                                }
                                $warn("Children parent slug '{$slug}' not found — children cards not populated.");
                            }
                        } else {
                            // Legacy install (no Cards section): nested manual cards.
                            $fallback = ContentIQImporter::$plugin->matrixBuilder
                                ->buildChildrenFallbackCards($refSet['intro'] ?? []);

                            if ($fallback['cardCount'] > 0) {
                                // Only if the field still exists (deleted from upgraded projects).
                                if ($block->getFieldLayout()?->getFieldByHandle('cardsInThisBlock') !== null) {
                                    $block->setFieldValue('cardsInThisBlock', 'manual');
                                }
                                $block->setFieldValue('entryCards', $fallback['cardRows']);
                                $block->setFieldValue('richText', $fallback['introHtml']);
                                $dirty = true;
                                $warn("Children parent slug '{$slug}' not found — created {$fallback['cardCount']} manual cards "
                                    . "from the block content instead. Unlock and re-sync after '{$slug}' is exported "
                                    . 'to switch to automatic child cards.');
                            } else {
                                $warn("Children parent slug '{$slug}' not found — children cards not populated.");
                            }
                        }
                    }
                }

                if ($dirty && !$dryRun) {
                    try {
                        // Nested matrix blocks are elements — saving the block
                        // persists its field changes; the owner needs no re-save.
                        if (!Craft::$app->elements->saveElement($block)) {
                            $warn('Could not save card references: '
                                . implode('; ', $block->getFirstErrors()));
                        }
                    } catch (Throwable $e) {
                        $warn('Could not save card references: ' . $e->getMessage());
                    }
                }
            }
        }

        return $warningsByEntry;
    }

    /**
     * Files a locked page's `assets[]`/`files[]` without touching its entry
     * content — the assets-only path every "skip because locked" branch
     * (`SyncJob`, `CpController::actionRunImport()`, the CLI's `--force`
     * gate) runs instead of skipping the page outright. Asset filing never
     * mutates entry fields, so it's exempt from the lock (see AGENTS.md's
     * "whole-page replace, locks are the editor's defence" principle) — except
     * where it would change the page: a folder-mode gallery shows every file in
     * its folder, so nothing enters, leaves or moves inside a folder one of the
     * page's galleries shows, in the export or in Craft. Those files are
     * reported, and arrive once the page is unlocked and synced.
     *
     * Mirrors the page-asset step inside `importPage()`/
     * `_importCollectionChild()`, but is the ONLY thing that runs for a
     * locked page — no config/section/entry-type resolution beyond what
     * `_preparePageAssetTargets()` itself needs. Wrapped in its own
     * try/catch (same per-page error isolation as `importPage()`'s outer
     * catch) — a failure here never escalates to a fatal result; it degrades
     * to a warning and zeroed counts, same as the rest of the page's normal
     * "locked" skip result.
     *
     * @param array $data   Decoded top-level JSON object for a single page.
     * @param bool  $dryRun If true, reports would-be counts without downloading.
     * @param Entry|null $entry The locked page's entry, whose own galleries count too.
     * @return array{pageAssets: array{created: int, reused: int, relocated: int, failed: int}, pageFiles: array{created: int, reused: int, relocated: int, failed: int}, folders: array{created: int}, warnings: string[], assetIds: array<string, int>}
     */
    public function importPageAssetsOnly(array $data, bool $dryRun = false, ?Entry $entry = null): array
    {
        ContentIQImporter::$plugin->images->forgetFailureReports();

        try {
            $config = $this->_getConfig();

            // A Call to Action page moves nothing — see _importSharedCtaPage().
            $isCta        = ($data['document']['content_type'] ?? null) === SharedCta::CONTENT_TYPE;
            $assetTargets = $this->_preparePageAssetTargets($data, $config, $dryRun, mayMove: !$isCta);

            // Locked entries get their empty per-page folders too.
            $folderResult = ['folders' => ['created' => 0], 'warnings' => []];
            $this->_ensurePageFolders($data, $assetTargets, $dryRun, $folderResult);

            $images   = ContentIQImporter::$plugin->images;
            $warnings = [];

            try {
                $frozen = array_merge(
                    $this->_resolveProtectedGalleryFolderIds(
                        is_array($data['blocks'] ?? null) ? $data['blocks'] : [],
                        $assetTargets['pageFolder'],
                        $assetTargets['isSitemap'],
                        true,
                    ),
                    $this->_shownGalleryFolderIds($data, $config, $entry),
                );
                $images->setFrozenFolderIds($frozen);
            } catch (Throwable $e) {
                // Not knowing what the page shows, file none of its images.
                Craft::warning('ContentIQImporter: could not read a locked page’s galleries: ' . $e->getMessage(), __METHOD__);
                $warnings[]     = 'This locked page’s images weren’t added because its galleries couldn’t be checked. Sync again to add them.';
                $data['assets'] = [];
                $data['linked_assets'] = array_filter(
                    is_array($data['linked_assets'] ?? null) ? $data['linked_assets'] : [],
                    fn ($item): bool => is_array($item) && !$this->_isImageItem($item),
                );
            }

            $assetsResult = $this->_importPageAssets($data, $assetTargets, $dryRun);
            // Plus the chosen gallery images, which only the page's blocks carry.
            $held = $assetsResult['held'] += $this->_countNewGalleryImages($data, $dryRun);

            if ($held > 0) {
                $warnings[] = $held === 1
                    ? '1 file wasn’t added because this page is locked. Unlock it and sync to add it.'
                    : "{$held} files weren’t added because this page is locked. Unlock it and sync to add them.";
            }

            $warnings = array_merge($warnings, $images->folderWarnings());

            $assetsResult['folders']  = $folderResult['folders'];
            $assetsResult['warnings'] = $this->_mergeProducerWarnings($data, array_merge($assetsResult['warnings'], $folderResult['warnings'], $warnings));

            return $assetsResult;
        } catch (Throwable $e) {
            Craft::error('ContentIQImporter: locked-entry asset filing failed: ' . $e->getMessage(), __METHOD__);

            return [
                'pageAssets' => $this->_emptyAssetCounts(),
                'pageFiles'  => $this->_emptyAssetCounts(),
                'folders'    => ['created' => 0],
                // ContentIQ's own top-level warnings[] still surface here —
                // see _mergeProducerWarnings() — this is a locked-page result
                // shown directly in the sync report (SyncJob/CpController/
                // ImportController), and producer facts apply even when this
                // narrower assets-only path itself throws.
                'warnings'   => $this->_mergeProducerWarnings($data, ['Could not file page assets: ' . $e->getMessage()]),
                'assetIds'   => [],
            ];
        }
    }

    /**
     * How many images picked in this export's galleries Craft doesn't have. A
     * locked page's blocks aren't built, so nothing else would count them.
     * Each file counts once, and one in the page's own file lists is left to
     * _importPageAssets(). Nothing is downloaded or written.
     *
     * @param array $data Decoded top-level JSON object for a single page.
     */
    private function _countNewGalleryImages(array $data, bool $dryRun): int
    {
        $listed = [];

        foreach (['assets', 'linked_assets'] as $list) {
            foreach (is_array($data[$list] ?? null) ? $data[$list] : [] as $item) {
                $id = is_array($item) ? ImageImportService::fileId($item) : '';

                if ($id !== '') {
                    $listed[$id] = true;
                }
            }
        }

        $new = [];

        foreach (is_array($data['blocks'] ?? null) ? $data['blocks'] : [] as $block) {
            if (!is_array($block) || ($block['type'] ?? '') !== 'image_gallery'
                || ($block['fields']['source'] ?? null) === 'folder'
                || !is_array($block['fields']['images'] ?? null)
            ) {
                continue;
            }

            foreach ($block['fields']['images'] as $image) {
                if (!is_array($image) || empty($image['url'])) {
                    continue;
                }

                $id = ImageImportService::fileId($image);

                if (!isset($listed[$id]) && !ContentIQImporter::$plugin->images->hasImage($image, $dryRun)) {
                    $new[$id] = true;
                }
            }
        }

        return count($new);
    }

    /**
     * Public entry point onto the same URI-regeneration Craft call
     * {@see _refreshUri()} performs internally, for callers that position an
     * entry in a structure themselves AFTER this service has already saved
     * it — currently `SyncJob` and `CpController`, immediately following
     * `Structures::append()`/`appendToRoot()`.
     *
     * Craft's own `Entry::afterMoveInStructure()` calls
     * `updateElementSlugAndUri($this, true, true, true)` — the trailing
     * `true` QUEUES the URI write as a separate `UpdateElementSlugsAndUris`
     * job rather than performing it inline. Because the sync itself runs as
     * a queue job, that queued write lands strictly after the current run
     * finishes, leaving `$entry->uri` empty for anything later in THIS run
     * that reads it — PASS 4's legacy-redirect sweep chief among them (see
     * `RedirectService::sweep()`). This method forces the write inline
     * instead: element only, other sites yes, descendants no, not queued.
     *
     * Failures are swallowed and logged rather than surfaced to a page
     * result — unlike {@see _refreshUri()}, callers here have no `$result`
     * array in scope at the point they call this (it's inside their own
     * structure-positioning `try`/`catch`, keyed to a different warning
     * message) — a missing URI is a front-end inconvenience, never a reason
     * to fail a sync.
     *
     * @param Entry $entry The entry just positioned in a structure.
     */
    public function refreshUri(Entry $entry): void
    {
        try {
            Craft::$app->getElements()->updateElementSlugAndUri($entry, true, false, false);
        } catch (Throwable $e) {
            Craft::error("ContentIQImporter: could not refresh URI for entry {$entry->id}: " . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Positions a page in its section's Structure using ContentIQ's own
     * per-parent sibling order, replacing the "always append" behaviour that
     * previously made any page written in a later, partial sync land LAST
     * among its siblings.
     *
     * `$parentId` must already be resolved by the caller (null → root level,
     * including the "parent slug not found" fallback — that warning is the
     * caller's responsibility, unchanged from before this method existed).
     * This method:
     *
     *   1. Loads the entry's current siblings under `$parentId` (root level
     *      when null), in structure order, excluding the entry itself.
     *   2. Fetches those siblings' stored `(sort_order, contentiq_page_id)`
     *      from `contentiq_entry_syncs` in one query.
     *   3. Uses the pure {@see StructureOrder::insertBeforeId()} to find the
     *      first sibling that should come after this page.
     *   4. `moveBefore()`s the entry there, or falls back to the existing
     *      `append()`/`appendToRoot()` when no sibling sorts after it (i.e.
     *      this page belongs at the end).
     *   5. Calls {@see refreshUri()} immediately after the move — same
     *      position relative to the move as the pre-existing inline call
     *      this replaces (see refreshUri()'s own docblock for why the order
     *      matters).
     *
     * A sibling with a null stored `sort_order` (a Craft-only entry, or one
     * that predates the column) is skipped by `insertBeforeId()` rather than
     * sorted first — it keeps its existing place instead of being shoved to
     * the front on every sync.
     *
     * Failures are caught and appended to `$warnings` by reference rather
     * than thrown — the same try/catch → warning pattern `SyncJob` and
     * `CpController` used inline before this method existed, so one bad
     * structure move never aborts the rest of a batch sync.
     *
     * @param Entry    $entry           The entry to position (already saved this run).
     * @param int|null $parentId        The resolved parent entry id, or null for root level.
     * @param int      $structureId     The section's Structure id.
     * @param int      $sortOrder       This page's `document.sort_order`.
     * @param int|null $contentiqPageId This page's `document.id`, for tie-breaking against siblings.
     * @param string[] $warnings        Reference to the caller's warnings array — appended to on failure.
     */
    public function positionInStructure(
        Entry $entry,
        ?int $parentId,
        int $structureId,
        int $sortOrder,
        ?int $contentiqPageId,
        array &$warnings,
    ): void {
        try {
            $structures = Craft::$app->getStructures();

            $siblingsQuery = Entry::find()
                ->structureId($structureId)
                ->status(null)
                ->andWhere(['not', ['elements.id' => $entry->id]])
                ->orderBy(['structureelements.lft' => SORT_ASC]);

            if ($parentId !== null) {
                $siblingsQuery->descendantOf($parentId)->descendantDist(1);
            } else {
                $siblingsQuery->level(1);
            }

            $siblingIds = $siblingsQuery->ids();

            $syncRows = empty($siblingIds)
                ? []
                : (new Query())
                    ->select(['element_id', 'sort_order', 'contentiq_page_id'])
                    ->from('{{%contentiq_entry_syncs}}')
                    ->where(['element_id' => $siblingIds])
                    ->indexBy('element_id')
                    ->all();

            $siblings = array_map(
                fn(int $siblingId): array => [
                    'id'        => $siblingId,
                    'sortOrder' => isset($syncRows[$siblingId]['sort_order']) ? (int)$syncRows[$siblingId]['sort_order'] : null,
                    'pageId'    => isset($syncRows[$siblingId]['contentiq_page_id']) ? (int)$syncRows[$siblingId]['contentiq_page_id'] : null,
                ],
                $siblingIds,
            );

            $beforeId = StructureOrder::insertBeforeId($siblings, $sortOrder, $contentiqPageId);

            if ($beforeId !== null) {
                $structures->moveBefore($structureId, $entry, $beforeId);
            } elseif ($parentId !== null) {
                $structures->append($structureId, $entry, $parentId);
            } else {
                $structures->appendToRoot($structureId, $entry);
            }

            $this->refreshUri($entry);
        } catch (Throwable $e) {
            $warnings[] = 'Could not update structure position: ' . $e->getMessage();
        }
    }

    // Private Methods
    // =========================================================================

    /**
     * Reduces a run's per-page result rows to the elements genuinely written
     * THIS run — the twin of the ack predicate in SyncJob::execute() (see its
     * "5b. Acknowledge..." block, ~SyncJob.php:454-464): success, not
     * skippedLocked/skippedDeselected/skipped, a real entryId, and a
     * contentiqPageId. Keep both predicates in sync — a page that shouldn't be
     * ack'd shouldn't be link-swept (or legacy-URL-redirected) either, for the
     * same reason (nothing was actually written for it).
     *
     * `legacyUrls` carries every written page's `legacyUrl` (possibly null) —
     * {@see \matrixcreate\contentiqimporter\services\RedirectService::sweep()}
     * is the one that filters out the empty ones, not this method.
     *
     * IMPORTANT: rows in $pageResults MUST be the unmodified {@see importPage()}
     * result (or a superset built with `$result + [...]`/direct key assignment
     * on `$result`) — never a hand-built array with only the skip flags and
     * entryId. PASS 3/PASS 4 read keys straight off these rows (`legacyUrl`
     * here; `cardRefs` is read by the caller before this method runs) that only
     * `importPage()` itself populates — a hand-rebuilt row silently drops them.
     *
     * @param array $pageResults This run's per-page result rows.
     * @return array{entryIds: int[], pageIds: int[], legacyUrls: array<int, ?string>}
     */
    private function _writtenPages(array $pageResults): array
    {
        $entryIds   = [];
        $pageIds    = [];
        $legacyUrls = [];

        foreach ($pageResults as $result) {
            if (($result['success'] ?? false)
                && empty($result['skippedLocked'])
                && empty($result['skippedDeselected'])
                && empty($result['skipped'])
                && ($result['entryId'] ?? null) !== null
                && !empty($result['contentiqPageId'])
            ) {
                $entryIds[]                     = $result['entryId'];
                $pageIds[]                       = $result['contentiqPageId'];
                $legacyUrls[$result['entryId']] = $result['legacyUrl'] ?? null;
            }
        }

        return [
            'entryIds'   => array_values(array_unique($entryIds)),
            'pageIds'    => array_values(array_unique($pageIds)),
            'legacyUrls' => $legacyUrls,
        ];
    }

    /**
     * Loads the content_types routing map, per-slug replace at each layer:
     *
     *   defaults.php  ←  settings.collectionMappings (CP Mappings screen)  ←  config/contentiq.php 'content_types'
     *
     * The config file stays the dev escape hatch and wins over the UI. Settings
     * rows with an empty/missing `section` are filtered out before merging, so an
     * empty collectionMappings leaves the result byte-identical to the old
     * defaults ← file merge.
     *
     * Cached after the first call.
     *
     * @return array<string, array>
     */
    private function _getContentTypesMap(): array
    {
        if ($this->_contentTypesMap !== null) {
            return $this->_contentTypesMap;
        }

        $defaults    = require dirname(__DIR__) . '/config/defaults.php';
        $defaultMap  = is_array($defaults['content_types'] ?? null) ? $defaults['content_types'] : [];

        // CP-managed mappings (project config) — drop rows with no section.
        $settings    = ContentIQImporter::$plugin->getSettings();
        $settingsMap = [];

        foreach ($settings->collectionMappings as $slug => $row) {
            if (!is_array($row) || empty($row['section'])) {
                continue;
            }

            $settingsMap[$slug] = $row;
        }

        // config/contentiq.php 'content_types' — the dev escape hatch, wins over the UI.
        $projectConfig = Craft::$app->getConfig()->getConfigFromFile('contentiq');
        $fileOverride  = (is_array($projectConfig) && is_array($projectConfig['content_types'] ?? null))
            ? $projectConfig['content_types']
            : [];

        // Per-slug replace — a later layer replaces a slug's whole definition.
        $this->_contentTypesMap = array_replace($defaultMap, $settingsMap, $fileOverride);

        return $this->_contentTypesMap;
    }

    /**
     * Imports a collection child (a page with document.content_type set).
     *
     * Collection children differ from standard pages: they carry a raw `content`
     * ProseMirror field (not a blocks array), route to their configured section,
     * never have a Craft parent (their collection parent is excluded from export),
     * and only carry SEO for portal-on collections. Content is serialised to HTML
     * and written to the configured contentField.
     *
     * When the wire also carries a non-empty `blocks[]`, the same Matrix/hero/CTA
     * machinery the page path uses runs via _buildBlockFieldValues() and is
     * merged in — routed to `blocksField` when the content_type configures one,
     * otherwise config['matrixField']. `blocks[]` can additionally carry an
     * optional `content` key: the page's explicitly-marked Body Text sections,
     * merged in page order, present only when the editor marked at least one
     * Body Text range (absent entirely when they marked none).
     *
     * §7.6/§7.6.1 (rulings O2/O4) — when blocks[] owns the page, contentField
     * takes the editor's Body Text, or is explicitly cleared to '' when there
     * is none — never left populated from a prior content-only sync. With no
     * hero block, the Body Text's first H1 is lifted into headingField, as on
     * the content-only path. A hero block owns the heading, so headingField is
     * then cleared to '', as it is when there's no H1 to lift (see
     * _buildCollectionChildContentFields()). Two guards fire around that
     * write: (1) the CP dry-run preview and the real sync report share the
     * same warning-generation code path, so both surface it identically; (2)
     * the first time this clears (or replaces with Body Text content or its
     * heading) a previously non-empty contentField/headingField, or replaces a
     * previously non-empty Matrix, a warning is added to the result (see
     * _buildBlockOwnershipWarnings()) — but nothing is ever actually written
     * to an existing entry unless a human has unlocked it (SyncJob's
     * per-entry auto-lock, untouched by this change).
     *
     * Returns the standard result shape with `contentType`/`sectionLabel` set, or a
     * non-fatal skip (success, skipped=true, warning) when the content_type is unmapped.
     *
     * @param array  $data
     * @param string $contentType
     * @param array  $config
     * @param bool   $dryRun
     * @param array  $result Pre-populated result skeleton (slug/title already set).
     * @return array
     */
    private function _importCollectionChild(array $data, string $contentType, array $config, bool $dryRun, array $result): array
    {
        $result['contentType'] = $contentType;

        // Same stale-map guard as importPage().
        ContentIQImporter::$plugin->nodes->setAssetKeys([]);

        // ContentIQ's own top-level `warnings[]` — see _mergeProducerWarnings().
        // $result generally already carries these (importPage(), this
        // method's only caller, merges them before delegating here), but
        // this method also merges its own copy so it behaves correctly if
        // ever called directly — deduped, so this is a no-op when the
        // caller already merged the same list.
        $result['warnings'] = $this->_mergeProducerWarnings($data, $result['warnings']);

        $slug  = $result['slug'];
        $title = $result['title'];

        // Resolve routing — unmapped content_type is skipped (non-fatal).
        $route = $this->getContentTypeRoute($contentType);
        if ($route === null) {
            $result['skipped']      = true;
            $result['success']      = true;
            $result['sectionLabel'] = $contentType;
            $result['warnings'][]   = "Content type '{$contentType}' has no mapping — page skipped. Map it under ContentiQ → Mappings (or add a content_types override in config/contentiq.php).";
            Craft::warning("ContentIQImporter: unmapped content_type '{$contentType}' for page '{$slug}' — skipped.", __METHOD__);

            return $result;
        }

        $sectionHandle      = $route['section'];
        $entryTypeHandle    = $route['entryType'];
        $contentFieldHandle = $route['contentField'];
        $headingFieldHandle = $route['headingField'] ?? null;
        $blocksFieldHandle  = $route['blocksField'] ?? null;

        $section = Craft::$app->entries->getSectionByHandle($sectionHandle);
        if ($section === null) {
            return $this->_fatal($result, "Section '{$sectionHandle}' (content type '{$contentType}') not found in Craft. Check config/contentiq.php.");
        }

        $entryType = Craft::$app->entries->getEntryTypeByHandle($entryTypeHandle);
        if ($entryType === null) {
            return $this->_fatal($result, "Entry type '{$entryTypeHandle}' (content type '{$contentType}') not found in Craft. Check config/contentiq.php.");
        }

        $result['sectionLabel'] = $section->name ?: $contentType;

        // Prepare image service (used by SEO og_image import) and file this
        // page's assets[]/files[] — see importPage()'s step 4 for the full
        // rationale; identical here, just ahead of the collection-child's
        // own dry-run early return further down.
        $assetTargets = $this->_preparePageAssetTargets($data, $config, $dryRun);

        // Empty per-page folders first — see importPage()'s step 4.
        $this->_ensurePageFolders($data, $assetTargets, $dryRun, $result);

        $this->_setGalleryFolders($data, $assetTargets);
        $pageAssetsResult     = $this->_importPageAssets($data, $assetTargets, $dryRun);
        $result['pageAssets'] = $pageAssetsResult['pageAssets'];
        $result['pageFiles']  = $pageAssetsResult['pageFiles'];
        $result['linkedAssets'] = $pageAssetsResult['linkedAssets'];
        $result['warnings']   = array_merge($result['warnings'], $pageAssetsResult['warnings']);
        $assetIds             = $pageAssetsResult['assetIds'];

        // Key → Craft asset id for every render path (link marks, buttons).
        ContentIQImporter::$plugin->nodes->setAssetKeys($assetIds);

        // ContentIQ is transitioning collection children from a raw `content`
        // ProseMirror document to structured `blocks[]`. Current wire contract
        // (§7.6/§7.6.1 — rulings O2/O4): ranges marked up → `blocks[]` plus an
        // OPTIONAL `content` key holding the editor's explicitly-marked Body
        // Text sections, merged in page order (absent entirely when the
        // editor marked none); no ranges marked up → `content` holds the full
        // doc, no `blocks`, unchanged. Older ContentIQ deployments that still
        // only ever send blocks[] with no `content` key normalise identically
        // — $content stays [].
        $content   = $data['content'] ?? [];
        $blocks    = $data['blocks'] ?? [];
        $hasBlocks = !empty($blocks);

        // spec/INLINE-IMAGES-SPEC.md §3.2 — a real run only: any top-level
        // inline image node in $content whose key never resolved to a Craft
        // asset id (not among this page's assets[], or that item failed to
        // import) is silently omitted by NodesRenderer::renderDocument()
        // (pure/stateless — it raises no warnings of its own); surface it
        // here instead, once per missing key. Skipped entirely on a dry run
        // — assets aren't downloaded there (see _importPageAssets()), so
        // $assetIds is always empty and every image node would "miss"
        // trivially; that's expected silence, not something to warn about
        // (mirrors _handleAssetFolder()'s documented dry-run silence).
        if (!$dryRun) {
            foreach ($this->_missingInlineImageKeys($content, $assetIds) as $missingKey) {
                $result['warnings'][] = "Inline image '{$missingKey}' not found among imported assets; omitted from {$contentFieldHandle}.";
            }
        }

        // §7.6.1 — the target Matrix field for this content_type's blocks[],
        // needed both for the write below and for the guard-2 "was this
        // previously non-empty" warning check further down.
        $defaultMatrixHandle = $config['matrixField'] ?? 'contentBlocks';
        $targetMatrixHandle  = $blocksFieldHandle ?? $defaultMatrixHandle;

        $fieldValues = $this->_buildCollectionChildContentFields(
            $content,
            $hasBlocks,
            $contentFieldHandle,
            $headingFieldHandle,
            $assetIds,
            $blocks,
            $headingFieldHandle !== null
                && $entryType->getFieldLayout()->getFieldByHandle($headingFieldHandle) !== null,
        );

        // Whether the contentField write above carries non-empty Body Text —
        // drives the "clearing" vs "replacing" wording of the guard-2
        // warning further down (_buildBlockOwnershipWarnings()). Derived from
        // the rendered value, not the raw doc, so a semantically-empty doc
        // (e.g. {type: doc, content: []}) still reads as a clear.
        $hasBodyTextContent = $hasBlocks && ($fieldValues[$contentFieldHandle] ?? '') !== '';

        // Out params from _buildBlockFieldValues() below, for the post-save
        // _writeNestedActionButtons() calls further down — stay empty (a
        // no-op there) when $hasBlocks is false.
        $blockKeyConsumption  = [];
        $pendingNestedButtons = [];

        // When blocks[] is present and non-empty, run the same Matrix/hero/CTA
        // machinery the page path uses. Absent or empty blocks[] leaves this
        // entirely untouched (pre-§7.1 behaviour).
        if ($hasBlocks) {
            // R9 (Image Gallery folder mode, docs/assets.md) — see the
            // matching call in importPage() for the full rationale. $blocks
            // was already extracted above (line ~943); $assetTargets from
            // this method's own _preparePageAssetTargets() call.
            ContentIQImporter::$plugin->images->setProtectedFolderIds(
                $this->_resolveProtectedGalleryFolderIds($blocks, $assetTargets['pageFolder'], $assetTargets['isSitemap'], $dryRun),
            );

            $blockFieldValues = $this->_buildBlockFieldValues(
                $data,
                $dryRun,
                $result,
                $entryType->getFieldLayout(),
                $blockKeyConsumption,
                $pendingNestedButtons,
            );

            // Route this content_type's blocks to its configured Matrix field
            // (defaults to config['matrixField'] — see 'blocksField' in content_types).
            if ($blocksFieldHandle !== null
                && $blocksFieldHandle !== $defaultMatrixHandle
                && array_key_exists($defaultMatrixHandle, $blockFieldValues)
            ) {
                $blockFieldValues[$blocksFieldHandle] = $blockFieldValues[$defaultMatrixHandle];
                unset($blockFieldValues[$defaultMatrixHandle]);
            }

            $fieldValues = array_merge($fieldValues, $blockFieldValues);
        }

        // SEO is only present for portal-on collections — set it only when supplied.
        if (!empty($data['seo'])) {
            $fieldValues = array_merge($fieldValues, $this->_resolveSeoFields($data['seo'], $config, $dryRun, $result));
        }

        // As in importPage(): after the last of this page's images.
        $result['galleryWarnings'] = ContentIQImporter::$plugin->images->moveReplacedFromProtectedFolders($dryRun);
        $result['warnings']        = array_merge($result['warnings'], $result['galleryWarnings']);

        // Find existing entry — delegates to findExistingEntry(), the single
        // resolution path shared with importPage()'s main branch and SyncJob's
        // lock check, so the three never disagree about which entry a page maps to.
        $existing = $this->findExistingEntry($data);

        if ($existing !== null) {
            $result['entryFound'] = true;
            $result['entryId']    = $existing->id;
        }

        // §7.6.1 guard 2 / §7.7 — warn (in both the CP dry-run preview and the
        // real sync report — this check runs before the dry-run early return
        // below) the first time this write is about to clear (or replace with
        // Body Text content — see $hasBodyTextContent above) a previously
        // non-empty contentField/headingField, or replace a previously
        // non-empty Matrix with new element IDs. Read-only against $existing's
        // CURRENT values; never silent, since an unlocked sync's write is
        // irreversible in place (Craft revision history is the only recovery).
        if ($hasBlocks && $existing !== null) {
            $layout = $existing->getFieldLayout();

            $contentWasNonEmpty = $layout?->getFieldByHandle($contentFieldHandle) !== null
                && $this->_isFieldValueNonEmpty($existing->getFieldValue($contentFieldHandle));

            $headingWasNonEmpty = $headingFieldHandle !== null
                && $layout?->getFieldByHandle($headingFieldHandle) !== null
                && $this->_isFieldValueNonEmpty($existing->getFieldValue($headingFieldHandle));

            $existingBlockCount = 0;
            if ($layout?->getFieldByHandle($targetMatrixHandle) !== null) {
                $matrixValue = $existing->getFieldValue($targetMatrixHandle);
                $existingBlockCount = method_exists($matrixValue, 'count') ? $matrixValue->count() : 0;
            }

            $result['warnings'] = array_merge($result['warnings'], $this->_buildBlockOwnershipWarnings(
                $contentWasNonEmpty,
                $headingWasNonEmpty,
                $existingBlockCount,
                $contentFieldHandle,
                $headingFieldHandle,
                $targetMatrixHandle,
                $hasBodyTextContent,
                $headingWasNonEmpty ? $existing->getFieldValue($headingFieldHandle) : '',
                $headingFieldHandle !== null ? ($fieldValues[$headingFieldHandle] ?? '') : '',
            ));
        }

        if ($dryRun) {
            $result['success'] = true;

            return $result;
        }

        if ($existing !== null) {
            $filtered = $this->_filterToValidFields($fieldValues, $existing->getFieldLayout(), $result);
            $result['seoFieldCount'] = $this->_countSeoFields($filtered, $config);
            $existing->title = $title;
            $this->_applyPostDate($existing, $data, (bool)($config['postDate']['collections'] ?? true), $result);

            // Sweep stale nested `actionButtons` entries BEFORE this write
            // replaces $existing's Matrix — see _deleteStaleNestedActionButtons()'s
            // docblock. Only when $hasBlocks: that's the only case this save
            // actually replaces $targetMatrixHandle (see _buildBlockFieldValues()) —
            // an absent/empty blocks[] leaves the field (and its blocks) untouched.
            if ($hasBlocks) {
                $this->_deleteStaleNestedActionButtons($existing, $targetMatrixHandle, $config, $result);
            }

            $existing->setFieldValues($filtered);

            if (!Craft::$app->getElements()->saveElement($existing, false)) {
                $errors = implode(', ', $existing->getFirstErrors());

                return $this->_fatal($result, "Failed to save entry: {$errors}");
            }

            $this->_refreshUri($existing, $result);

            // Text block CTA buttons queued as CKEditor nested `actionButtons`
            // entries — same mechanism as importPage(), see
            // _writeNestedActionButtons()'s docblock. $targetMatrixHandle is
            // the field this content_type's blocks actually saved under
            // (may differ from config['matrixField'] — see 'blocksField').
            $this->_writeNestedActionButtons($existing, $pendingNestedButtons, $blockKeyConsumption, $targetMatrixHandle, $result);

            ContentIQImporter::$plugin->images->addRunEntry((int)$existing->id);

            $result['entryId'] = $existing->id;
            $result['success'] = true;

            return $result;
        }

        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId    = $entryType->id;
        $entry->siteId    = Craft::$app->getSites()->getPrimarySite()->id;
        $entry->title     = $title;
        $entry->slug      = $slug;
        $this->_applyPostDate($entry, $data, (bool)($config['postDate']['collections'] ?? true), $result);

        $filtered = $this->_filterToValidFields($fieldValues, $entryType->getFieldLayout(), $result);
        $result['seoFieldCount'] = $this->_countSeoFields($filtered, $config);
        $entry->setFieldValues($filtered);

        if (!Craft::$app->getElements()->saveElement($entry, false)) {
            $errors = implode(', ', $entry->getFirstErrors());
            $this->_logNestedErrors($entry);

            return $this->_fatal($result, "Failed to save entry: {$errors}");
        }

        $this->_refreshUri($entry, $result);

        // Text block CTA buttons queued as CKEditor nested `actionButtons`
        // entries — see the matching call in the existing-entry branch above.
        $this->_writeNestedActionButtons($entry, $pendingNestedButtons, $blockKeyConsumption, $targetMatrixHandle, $result);

        ContentIQImporter::$plugin->images->addRunEntry((int)$entry->id);

        $result['entryId'] = $entry->id;
        $result['success'] = true;

        return $result;
    }

    /**
     * Generates and persists the entry's URI after a validation-skipped save.
     *
     * The importer saves collection children with saveElement($entry, false) to
     * bypass nested-Matrix validation, but URI generation in Craft is a
     * validation-time concern (ElementUriValidator), so a skipped save leaves
     * uri = null — the entry has no front-end URL (no globe link in the CP).
     * updateElementSlugAndUri() regenerates and writes slug + URI directly
     * without re-running element validation.
     *
     * Pages get this for free via Structures::append() → afterMoveInStructure();
     * collection children are channel entries with no structure step, so the
     * importer must trigger it explicitly. No-op when the section has no URLs
     * (setElementUri just leaves uri = null).
     *
     * @param Entry $entry
     * @param array $result
     */
    private function _refreshUri(Entry $entry, array &$result): void
    {
        try {
            Craft::$app->getElements()->updateElementSlugAndUri($entry, true, false);
        } catch (\Throwable $e) {
            $result['warnings'][] = 'Could not generate a front-end URL: ' . $e->getMessage();
        }
    }

    /**
     * Applies `document.original_publication_date` to `$entry->postDate`,
     * gated on the `postDate.pages`/`postDate.collections` config toggle
     * (`$enabled`, resolved by the caller — importPage() passes the 'pages'
     * key, _importCollectionChild() passes 'collections').
     *
     * Overwrites unconditionally on both create and update when a value is
     * set — whole-page replace, same as every other field this pipeline
     * writes (see AGENTS.md). The toggle off, or a null/empty date, leaves
     * `postDate` completely untouched: a brand-new entry keeps Craft's own
     * "now" stamp, an existing entry keeps whatever it already had.
     *
     * Parses with `DateTimeHelper::toDateTime($raw, true)` — the second
     * argument makes a bare `YYYY-MM-DD` (no time/timezone) resolve to
     * midnight in Craft's own system timezone rather than UTC. An
     * unparseable string is reported as a page warning and `postDate` is
     * left untouched rather than guessed at.
     *
     * @param Entry $entry   The entry about to be saved (existing or new).
     * @param array $data    Decoded top-level JSON object for a single page.
     * @param bool  $enabled The resolved postDate.pages/postDate.collections toggle.
     * @param array &$result Result array, mutated to add a warning on an unparseable date.
     * @return void
     */
    private function _applyPostDate(Entry $entry, array $data, bool $enabled, array &$result): void
    {
        if (!$enabled) {
            return;
        }

        $raw = $data['document']['original_publication_date'] ?? null;

        if (!is_string($raw) || trim($raw) === '') {
            return;
        }

        $parsed = DateTimeHelper::toDateTime($raw, true);

        if ($parsed === false) {
            $result['warnings'][] = "Could not parse original_publication_date '{$raw}' — postDate left unchanged.";

            return;
        }

        $entry->postDate = $parsed;
    }

    /**
     * Returns an empty result skeleton.
     *
     * @return array
     */
    private function _emptyResult(): array
    {
        return [
            'success'       => false,
            'slug'          => '',
            'entryId'       => null,
            'entryFound'    => false,
            'seoFieldCount' => 0,
            'blocks'        => [],
            'images'        => [],
            'blockNotes'    => '',
            'routingNotes'  => '',
            'warnings'      => [],
            'error'         => null,
            'skipped'       => false,
            'contentType'   => null,
            'sectionLabel'  => null,
            // ContentiQ's old-site URL for this page (RedirectService's PASS
            // 4 source) — see importPage()'s early-set legacyUrl assignment.
            'legacyUrl'     => null,
            // Page-level assets[]/files[] filing counts — see
            // _importPageAssets()/importPageAssetsOnly(). Untouched by any
            // Matrix/hero/SEO/card image field.
            'pageAssets'    => $this->_emptyAssetCounts(),
            'pageFiles'     => $this->_emptyAssetCounts(),
            'linkedAssets'  => $this->_emptyAssetCounts(),
            // Empty per-page asset folders newly created in Craft this run
            // (sitemap strategy, real run only) — see _ensurePageFolders().
            'folders'       => ['created' => 0],
        ];
    }

    /**
     * Returns a zeroed created/reused/relocated/failed count quadruple —
     * the shape of both `pageAssets` and `pageFiles` on a result array.
     * `failed` exists so a payload item that couldn't be imported is always
     * visible in the total, never just silently absent from it.
     *
     * @return array{created: int, reused: int, relocated: int, failed: int}
     */
    private function _emptyAssetCounts(): array
    {
        return ['created' => 0, 'reused' => 0, 'relocated' => 0, 'failed' => 0];
    }

    /**
     * Marks the result as a fatal error and returns it.
     *
     * @param array  $result
     * @param string $message
     * @return array
     */
    private function _fatal(array $result, string $message): array
    {
        Craft::error("ContentIQImporter: $message", __METHOD__);
        $result['success'] = false;
        $result['error']   = $message;

        return $result;
    }

    /**
     * Merges ContentIQ's own top-level `warnings: string[]` (always present
     * on the wire, often empty — e.g. "Inline image 'foo/bar.jpg' could not
     * be resolved and was omitted from Body Text.") into a page result's
     * warnings, prefixed `ContentiQ: ` so they read as distinct from
     * warnings this plugin raises itself.
     *
     * These are producer-side facts about what happened at export time, not
     * an outcome of this import — so every per-page entry point applies this
     * on BOTH dry runs and real runs, and as early as possible in its own
     * pipeline (before any validation/fatal-return branch), so a warning
     * still surfaces even when the page otherwise fails or is skipped.
     *
     * Read defensively: `$data['warnings']` missing or not itself an array
     * (an older ContentiQ payload predating this key, or a malformed one)
     * adds nothing — old payloads behave exactly as before this method
     * existed. Non-string items (int, null, nested array, …) are dropped
     * silently, never a fatal. Deduped against `$existingWarnings` by exact
     * string match, so re-running this (e.g. importPage() merging once,
     * then delegating to _importCollectionChild() which merges again) or a
     * future ContentiQ version independently reporting something the
     * plugin also warns about never shows the same line twice.
     *
     * @param array $data             Decoded top-level JSON object for a single page.
     * @param array $existingWarnings The result's warnings so far.
     * @return string[] $existingWarnings with any new, deduped, prefixed producer warnings appended.
     */
    private function _mergeProducerWarnings(array $data, array $existingWarnings): array
    {
        $producerWarnings = $data['warnings'] ?? null;

        if (!is_array($producerWarnings)) {
            return $existingWarnings;
        }

        foreach ($producerWarnings as $warning) {
            if (!is_string($warning)) {
                continue;
            }

            $prefixed = 'ContentiQ: ' . $warning;

            if (!in_array($prefixed, $existingWarnings, true)) {
                $existingWarnings[] = $prefixed;
            }
        }

        return $existingWarnings;
    }

    /**
     * Imports one file from ContentiQ's `unfiled` list ("Also import Unsorted
     * files") into its folder inside `assetFolder`, under both folder
     * strategies. Images go to `assetVolume`, everything else to
     * `documentVolume`, as a page's own files do.
     *
     * @param array $item The list's item.
     * @return array{outcome: string, reason: string|null, warning: string|null}
     *   `outcome` is `imported`, `here` or `failed`.
     */
    public function importUnsortedFile(array $item): array
    {
        $failed = static fn (string $reason): array => ['outcome' => 'failed', 'reason' => $reason, 'warning' => null];

        // No key would mean a new copy on every sync.
        if (empty($item['key']) || empty($item['url']) || !is_string($item['key']) || !is_string($item['url'])) {
            return $failed('ContentiQ sent no address for it.');
        }

        // An optional field that isn't text is treated as not sent.
        foreach (['filename', 'alt', 'mime', 'folder'] as $field) {
            if (isset($item[$field]) && !is_string($item[$field])) {
                unset($item[$field]);
            }
        }

        $config  = $this->_getConfig();
        $images  = ContentIQImporter::$plugin->images;
        $isImage = $this->_isImageItem($item);
        $path    = UnsortedFiles::folderPath((string)($config['assetFolder'] ?? 'contentiq'), $item['folder'] ?? null);

        $images->setAllowPrivateAssetUrls((bool)($config['allowPrivateAssetUrls'] ?? false));
        $images->setMaxVideoBytes((int)($config['maxVideoBytes'] ?? 200 * 1024 * 1024));

        $volume = $isImage ? ($config['assetVolume'] ?? 'images') : ($config['documentVolume'] ?? 'documents');

        try {
            $isImage ? $images->prepare($volume, $path) : $images->prepareDocuments($volume, $path);
        } catch (Throwable $e) {
            Craft::warning('ContentIQImporter: could not prepare the folder for an Unsorted file: ' . $e->getMessage(), __METHOD__);

            return $failed("Its folder couldn’t be made in the “{$volume}” volume.");
        }

        $result = $images->importUnfiled($item, $isImage);

        if ($result === null) {
            return $failed($images->getLastError() ?? 'It couldn’t be imported.');
        }

        return [
            'outcome' => $result['reused'] ? 'here' : 'imported',
            'reason'  => null,
            'warning' => $result['warning'],
        ];
    }

    /**
     * Loads and merges the contentiq config (project config + defaults).
     *
     * Cached after the first call — called once per PHP process.
     *
     * @return array
     */
    private function _getConfig(): array
    {
        if ($this->_config !== null) {
            return $this->_config;
        }

        $defaults = [
            'section'        => 'pages',
            'entryType'      => 'pages',
            'assetVolume'    => 'images',
            'assetFolder'    => 'contentiq',
            // 'flat' (default) is today's behaviour, byte-identical — every
            // page's images/files land in the single 'assetFolder' folder.
            // 'sitemap' files each page's assets/files under a folder path
            // mirroring document.path (ancestor titles), with relocation of
            // drifted reuses and a legacy-folder Step B fallback. See
            // AssetFolderPath and docs/assets.md.
            'assetFolderStrategy' => 'flat',
            // Volume for files[] items (non-image assets, e.g. PDFs) — see
            // ImageImportService::importFile()/prepareDocuments(). Only
            // resolved (and only throws if misconfigured) when a page
            // actually carries files[].
            'documentVolume' => 'documents',
            // Dev-only bypass of the SSRF public-host refusal on asset
            // downloads (ImageImportService::_download()) — for a local
            // ContentiQ instance on a loopback-resolving dev domain (e.g.
            // contentiq.test → 127.0.0.1). Only ever takes effect when
            // Craft::$app->getConfig()->getGeneral()->devMode is ALSO true —
            // inert in production even if left on by accident. See
            // docs/assets.md.
            'allowPrivateAssetUrls' => false,
            // Download size cap for video files (Text & Media video, asset
            // source). Images/documents keep the fixed 25 MiB cap. See
            // ImageImportService::setMaxVideoBytes() and docs/assets.md.
            'maxVideoBytes' => 200 * 1024 * 1024,
            // Download cap for EACH video file of a hero_style 'video' hero (50 MiB).
            // Applied per call (ImageImportService::importFromField()'s
            // $maxBytes), not via the run-wide maxVideoBytes setter. Desktop
            // video over the cap → textImage + page warning; mobile video over
            // the cap → dropped + page warning.
            'maxHeroVideoBytes' => 50 * 1024 * 1024,
            'matrixField'    => 'contentBlocks',
            'seoField'       => 'seo',
            'blockOverrides' => [],
            // Hero ContentBlock carousel handles (nested inside the 'hero'
            // field) — see _buildHeroInnerFields() and docs/block-mapping.md
            // "Hero". Starter-convention defaults; override per-project in
            // config/contentiq.php if a fork named them differently.
            'heroMediaModeField'       => 'heroMediaMode',          // Dropdown: singleImage|carousel
            'heroCarouselDesktopField' => 'heroCarouselDesktopImages',  // Assets (many)
            'heroCarouselMobileField'  => 'heroCarouselMobileImages',   // Assets (many)
            // hero_style 'video' handles (Royal Hotel model: two videos, two poster frames).
            'heroDesktopVideoField'    => 'desktopVideo',               // Asset (one, video)
            'heroMobileVideoField'     => 'mobileVideo',                // Asset (one, video)
            'heroDesktopPosterField'   => 'desktopPosterFrame',         // Asset (one, image)
            'heroMobilePosterField'    => 'mobilePosterFrame',          // Asset (one, image)
            // DIFF-AWARE Matrix writes — off by default. This rewrites the core
            // Matrix save path and cannot be integration-tested outside a live
            // Craft instance (no runtime/test harness here — see tests/). Flip
            // on per-project in config/contentiq.php only after validating the
            // live-validation checklist in docs/block-mapping.md. See MatrixBuilder::build()
            // and importPage()'s block-map load/record steps.
            'preserveBlockIdentity' => false,
            // CTA source routing (fields.source === 'global') — see
            // _resolveCtaBlocks()/_resolveGlobalCtaEntry()/_buildFooterGlobalCtaField()
            // and docs/globals.md. These are the Craft Starter's own handles;
            // override per-project in config/contentiq.php if a fork renamed them.
            'footerCtaField'           => 'callToAction',      // ContentBlock field on pages/homepage
            'footerCtaShowGlobalField' => 'showGlobalCallToAction',  // Lightswitch nested inside it
            'globalContentSet'         => 'globalContent',           // Global set holding the relation
            'globalChooseCtaField'     => 'globalChooseCallToAction', // Entries field on that global set
            // Shared Call to Action variable text (export 1.9.0): plain-text
            // fields on the Matrix `callToAction` block (ctaVariableValue/
            // ctaVariableSource) and on the global set for the site-wide slot.
            'ctaVariableValueField'        => 'ctaVariableValue',
            'ctaVariableSourceField'       => 'ctaVariableSource',
            'globalCtaVariableValueField'  => 'globalCtaVariableValue',
            'globalCtaVariableSourceField' => 'globalCtaVariableSource',
            // document.original_publication_date -> Craft postDate, per page
            // kind. Overwrites on both create and update (whole-page replace
            // — see AGENTS.md); a null/empty date or a false toggle leaves
            // postDate completely untouched. See _applyPostDate() and
            // docs/import-pipeline.md.
            'postDate' => [
                'pages'       => true,
                'collections' => true,
            ],
            // document.legacy_url -> Retour static redirects, PASS 4 of
            // runPostPasses(). Requires nystudio107/craft-retour installed
            // AND enabled on the target site — never a composer dependency
            // of this plugin (see AGENTS.md). See RedirectService::sweep()
            // and docs/import-pipeline.md.
            'redirects' => [
                'enabled'  => true,
                'httpCode' => 301,
            ],
        ];

        $projectConfig = Craft::$app->getConfig()->getConfigFromFile('contentiq');
        $merged        = array_replace_recursive($defaults, is_array($projectConfig) ? $projectConfig : []);

        $this->_config = $merged;

        return $merged;
    }

    /**
     * Resolves this page's images/documents targets and calls
     * `ImageImportService::prepare()`/`prepareDocuments()` — the shared setup
     * behind step 4 of `importPage()`, `_importCollectionChild()`, and the
     * locked-entry assets-only path (`importPageAssetsOnly()`).
     *
     * Under `assetFolderStrategy: 'flat'` (default) this is byte-identical to
     * the plugin's pre-1.25.0 behaviour: images always resolve to the
     * configured `assetFolder` base, no relocation, no legacy fallback.
     * Under `'sitemap'`, the folder is derived from `document.path` (via
     * `AssetFolderPath::forDocument()`) with `assetFolder` as its base — a
     * missing/empty `document.path` (older ContentiQ, or a page ContentiQ
     * couldn't place) falls back to that same flat base folder. Documents
     * (`prepareDocuments()`) are only resolved when the page actually carries
     * `files[]` — a project with no `documentVolume` configured (or no such
     * volume in Craft) never has it called.
     *
     * `$dryRun` is threaded straight into `prepare()`/`prepareDocuments()` —
     * a dry run (CLI `--dry-run`, the CP upload Preview screen, which never
     * even reaches a lock check) must resolve read-only (`findFolder()`,
     * never `ensureFolderByFullPathAndVolume()`), or previewing a sitemap
     * project creates its entire per-page VolumeFolder tree just from
     * clicking Preview.
     *
     * A missing/misconfigured `documentVolume` is caught here, not left to
     * propagate — it means this one page's `files[]` can't be filed, not
     * that the whole page import should fail. `documentsReady` in the
     * returned array tells `_importPageAssets()` to skip the `files[]` loop
     * entirely; the caught exception's message becomes a page-level warning.
     *
     * @param array $data   Decoded top-level JSON object for a single page.
     * @param array $config Merged contentiq config.
     * @param bool  $dryRun If true, resolves folders read-only — no folder records created.
     * @param bool  $mayMove False leaves every file Craft already has where it is.
     * @return array{pageFolder: string, isSitemap: bool, documentsReady: bool, warnings: string[]}
     */
    private function _preparePageAssetTargets(array $data, array $config, bool $dryRun, bool $mayMove = true): array
    {
        $isSitemap  = ($config['assetFolderStrategy'] ?? 'flat') === 'sitemap';
        $baseFolder = $config['assetFolder'] ?? 'contentiq';
        $documentPath = $data['document']['path'] ?? null;

        $pageFolder = ($isSitemap && is_array($documentPath) && !empty($documentPath))
            ? AssetFolderPath::forDocument($documentPath, $baseFolder)
            : $baseFolder;

        // Dev-only SSRF-refusal bypass — ImageImportService re-checks
        // Craft's own devMode itself before ever honouring this, so passing
        // the raw config value through unconditionally here is safe even in
        // production (see ImageImportService::_privateUrlBypassActive()).
        ContentIQImporter::$plugin->images->setAllowPrivateAssetUrls((bool)($config['allowPrivateAssetUrls'] ?? false));
        ContentIQImporter::$plugin->images->setMaxVideoBytes((int)($config['maxVideoBytes'] ?? 200 * 1024 * 1024));

        $volumeHandle = $config['assetVolume'] ?? 'images';

        ContentIQImporter::$plugin->images->prepare(
            $volumeHandle,
            $pageFolder,
            $dryRun,
            relocate: $isSitemap && $mayMove,
            legacyFolderPath: $isSitemap ? $baseFolder : null,
        );

        $documentsReady = false;
        $warnings       = [];
        $files          = $data['files'] ?? [];

        // linked_assets[] that are not images also file into the Documents
        // volume (images go through the images volume, already prepared).
        $linkedFiles = array_values(array_filter(
            is_array($data['linked_assets'] ?? null) ? $data['linked_assets'] : [],
            fn($item) => is_array($item) && !$this->_isImageItem($item),
        ));
        $files = array_merge(is_array($files) ? $files : [], $linkedFiles);

        if (!empty($files)) {
            $documentVolumeHandle = $config['documentVolume'] ?? 'documents';

            try {
                ContentIQImporter::$plugin->images->prepareDocuments(
                    $documentVolumeHandle,
                    $pageFolder,
                    $dryRun,
                    relocate: $isSitemap && $mayMove,
                    legacyFolderPath: $isSitemap ? $baseFolder : null,
                );
                $documentsReady = true;
            } catch (Throwable $e) {
                $fileCount = is_array($files) ? count($files) : 0;
                $warnings[] = "Documents volume '{$documentVolumeHandle}' not found — {$fileCount} file(s) skipped. Check the 'documentVolume' key in config/contentiq.php.";
                Craft::warning("ContentIQImporter: documents volume '{$documentVolumeHandle}' not found — page files skipped: " . $e->getMessage(), __METHOD__);
            }
        }

        return [
            'pageFolder'     => $pageFolder,
            'isSitemap'      => $isSitemap,
            'documentsReady' => $documentsReady,
            'warnings'       => $warnings,
        ];
    }

    /**
     * Ensures a Craft folder exists for every ContentIQ per-page asset folder
     * in the export's `folders[]` (`{name, sort_order}`), so an EMPTY folder
     * (no asset ever filed into it) still appears in Craft — otherwise a
     * folder name rides only on `assets[]`/`files[]` items and the sub-folder
     * is created only when an asset is filed into it. Additive wire key: an
     * older ContentIQ that omits `folders` is a no-op, as is a non-array
     * value or a name that is empty / sanitises to nothing.
     *
     * Runs ONLY under `assetFolderStrategy: 'sitemap'` and ONLY on a real run
     * — never on a dry run / CP Preview (docs/assets.md: dry run never
     * creates a folder record). Each folder is `AssetFolderPath::withSubfolder()`
     * of the RAW page folder path (`$targets['pageFolder']`, not a
     * `VolumeFolder->path`, which carries a trailing slash) — the same path
     * `_importPageAssets()` files into — in the IMAGES volume, resolved via
     * `ImageImportService::resolveFolderByPath()` (read-only first, so only
     * folders that did not already exist are counted). Names are deduped
     * after sanitising (same-named ContentIQ folders collapse into one).
     * Craft never deletes or renames a folder here.
     *
     * A failure on one folder is a warning, not a page failure. Adds to
     * `$result['folders']['created']` and, on failure, `$result['warnings']`.
     *
     * @param array $data    Decoded top-level JSON object for a single page.
     * @param array $targets `_preparePageAssetTargets()`'s return value.
     * @param bool  $dryRun
     * @param array $result  Page result (or any array with `folders`/`warnings`), updated in place.
     * @return void
     */
    private function _ensurePageFolders(array $data, array $targets, bool $dryRun, array &$result): void
    {
        if ($dryRun || empty($targets['isSitemap']) || !is_array($data['folders'] ?? null)) {
            return;
        }

        $images     = ContentIQImporter::$plugin->images;
        $pageFolder = $targets['pageFolder'];
        $paths      = [];

        foreach ($data['folders'] as $folder) {
            $name = is_array($folder) ? ($folder['name'] ?? null) : null;

            if (!is_string($name) || trim($name) === '') {
                continue;
            }

            $path = AssetFolderPath::withSubfolder($pageFolder, $name);

            // withSubfolder() falls back to the page folder itself when the
            // name sanitises to nothing — not a sub-folder, nothing to ensure.
            if ($path === $pageFolder) {
                continue;
            }

            $paths[$path] = true;
        }

        foreach (array_keys($paths) as $path) {
            try {
                if ($images->resolveFolderByPath($path, true) !== null) {
                    continue;
                }

                if ($images->resolveFolderByPath($path, false) !== null) {
                    $result['folders']['created'] = ($result['folders']['created'] ?? 0) + 1;
                }
            } catch (Throwable $e) {
                $result['warnings'][] = "Could not create asset folder \"{$path}\": " . $e->getMessage();
                Craft::warning('ContentIQImporter: page folder creation failed: ' . $e->getMessage(), __METHOD__);
            }
        }
    }

    /**
     * Files a page's `assets[]` (images, ContentIQ's per-page asset export)
     * and `files[]` (non-images, e.g. PDFs) through `ImageImportService`,
     * independent of any Matrix/hero/SEO/card field — nothing here is
     * attached to an entry field, it only creates/reuses/relocates Craft
     * assets and upserts their key mapping (idempotent, like every other
     * image import path).
     *
     * Called by `importPage()`/`_importCollectionChild()` (after
     * `_preparePageAssetTargets()`, before the DB transaction — this is
     * network I/O, same as the existing block/hero/SEO image steps) and by
     * `importPageAssetsOnly()` for a locked entry. Under `assetFolderStrategy:
     * 'sitemap'` ONLY, a per-item `folder` value (a ContentIQ per-page asset
     * folder) adds one more level under the page folder — under `'flat'` an
     * item's `folder` is ignored so every other client site stays
     * byte-identical to pre-1.25.0 behaviour, not one folder deeper than
     * `assetFolder`. `files[]` is skipped entirely when `$targets['documentsReady']`
     * is false (a misconfigured `documentVolume` — see `_preparePageAssetTargets()`,
     * whose warning is already folded into the returned `warnings`).
     *
     * A single bad item (missing `url`, or a download failure) is skipped
     * with a warning and does not fail the rest of the page — same
     * per-item error isolation as `MatrixBuilder::_handleImages()`.
     *
     * @param array $data    Decoded top-level JSON object for a single page.
     * @param array $targets `_preparePageAssetTargets()`'s return value.
     * @param bool  $dryRun  If true, reports would-be counts without downloading.
     * A `null` return from `importFromField()`/`importFile()` (a download
     * failure, an unrecognisable item, etc. — see `ImageImportService`) is
     * tallied into `failed` and warned about here too, not just a thrown
     * exception — otherwise a payload item simply vanishes from the count
     * with nothing to explain the gap between what ContentiQ sent and what
     * actually landed in Craft.
     *
     * `assetIds` (spec/INLINE-IMAGES-SPEC.md §3.2) maps each imported/reused
     * `assets[]` item's storage `key` to the Craft asset id `importFromField()`
     * resolved it to — feeds `NodesRenderer::renderDocument()`'s inline-image
     * arm in `_importCollectionChild()`. `files[]` items are never added (no
     * `content`-payload node references a document). On a dry run `id` is
     * always null (see `ImageImportService::_importAsset()`), so the map
     * stays empty — no ids exist yet to hand to the renderer.
     *
     * @return array{pageAssets: array{created: int, reused: int, relocated: int, failed: int}, pageFiles: array{created: int, reused: int, relocated: int, failed: int}, warnings: string[], assetIds: array<string, int>, held: int}
     *   `held` counts files a locked page's gallery folder didn't take; they are in no other count.
     */
    private function _importPageAssets(array $data, array $targets, bool $dryRun): array
    {
        $images = ContentIQImporter::$plugin->images;

        $pageFolder     = $targets['pageFolder'];
        $isSitemap      = $targets['isSitemap'];
        $documentsReady = $targets['documentsReady'];

        $pageAssets = $this->_emptyAssetCounts();
        $pageFiles  = $this->_emptyAssetCounts();
        $warnings   = $targets['warnings'];
        $assetIds   = [];
        $held       = [];  // by key, so a file listed twice counts once

        foreach ($data['assets'] ?? [] as $asset) {
            if (!is_array($asset) || empty($asset['url'])) {
                $pageAssets['failed']++;
                $warnings[] = 'Could not import page asset "' . $this->_pageAssetItemLabel($asset) . '" — missing or invalid "url".';
                continue;
            }

            try {
                $folderOverride = ($isSitemap && !empty($asset['folder']))
                    ? AssetFolderPath::withSubfolder($pageFolder, (string)$asset['folder'])
                    : null;

                $result = $images->importFromField($asset, $dryRun, folderPathOverride: $folderOverride);

                if (!empty($result['held'])) {
                    $held[ImageImportService::fileId($asset) ?: count($held)] = true;
                } elseif ($result !== null) {
                    $this->_tallyAssetResult($pageAssets, $result);

                    // Record the key → Craft asset id mapping for the inline-image
                    // renderer — see this method's docblock. $result['id'] is
                    // always null on a dry run, so this is a no-op there.
                    if (!empty($asset['key']) && $result['id'] !== null) {
                        $assetIds[(string)$asset['key']] = (int)$result['id'];
                    }

                    // A non-fatal, item-level context warning (a Step A
                    // self-heal drop, or a relocation whose physical file
                    // wasn't found) — the item still resolved successfully,
                    // this just explains something noteworthy about how.
                    if (!empty($result['warning'])) {
                        $warnings[] = $result['warning'];
                    }
                } else {
                    $pageAssets['failed']++;
                    if ($images->claimFailureReport($asset)) {
                        $warnings[] = 'Could not import page asset "' . $this->_pageAssetItemLabel($asset) . '" — see the Craft log for details.';
                    }
                }
            } catch (Throwable $e) {
                $pageAssets['failed']++;
                if ($images->claimFailureReport($asset)) {
                    $warnings[] = 'Could not import page asset "' . $this->_pageAssetItemLabel($asset) . '": ' . $e->getMessage();
                }
                Craft::warning('ContentIQImporter: page asset import failed: ' . $e->getMessage(), __METHOD__);
            }
        }

        if ($documentsReady) {
            foreach ($data['files'] ?? [] as $file) {
                if (!is_array($file) || empty($file['url'])) {
                    $pageFiles['failed']++;
                    $warnings[] = 'Could not import page file "' . $this->_pageAssetItemLabel($file) . '" — missing or invalid "url".';
                    continue;
                }

                try {
                    $folderOverride = ($isSitemap && !empty($file['folder']))
                        ? AssetFolderPath::withSubfolder($pageFolder, (string)$file['folder'])
                        : null;

                    $result = $images->importFile($file, $dryRun, folderPathOverride: $folderOverride);

                    if (!empty($result['held'])) {
                        $held[ImageImportService::fileId($file) ?: count($held)] = true;
                    } elseif ($result !== null) {
                        $this->_tallyAssetResult($pageFiles, $result);

                        // files[] keys join the map too, so a link mark / button
                        // that points at a document can resolve to its asset id.
                        if (!empty($file['key']) && $result['id'] !== null) {
                            $assetIds[(string)$file['key']] = (int)$result['id'];
                        }

                        // See the assets[] loop above — same non-fatal
                        // item-level context warning.
                        if (!empty($result['warning'])) {
                            $warnings[] = $result['warning'];
                        }
                    } else {
                        $pageFiles['failed']++;
                        if ($images->claimFailureReport($file)) {
                            $warnings[] = 'Could not import page file "' . $this->_pageAssetItemLabel($file) . '" — see the Craft log for details.';
                        }
                    }
                } catch (Throwable $e) {
                    $pageFiles['failed']++;
                    if ($images->claimFailureReport($file)) {
                        $warnings[] = 'Could not import page file "' . $this->_pageAssetItemLabel($file) . '": ' . $e->getMessage();
                    }
                    Craft::warning('ContentIQImporter: page file import failed: ' . $e->getMessage(), __METHOD__);
                }
            }
        }

        // linked_assets[] (schema 1.7.0) — files the page's links and buttons
        // point at. Import if missing, NEVER relocate (a file shared by two
        // pages would hop folders every sync) and ignore `folder`. Runs after
        // files[] so an asset in both lists is placed by files[] first.
        $linkedAssets = $this->_emptyAssetCounts();

        foreach (is_array($data['linked_assets'] ?? null) ? $data['linked_assets'] : [] as $item) {
            if (!is_array($item) || empty($item['url'])) {
                $linkedAssets['failed']++;
                $warnings[] = 'Could not import linked file "' . $this->_pageAssetItemLabel($item) . '" — missing or invalid "url".';
                continue;
            }

            $isImage = $this->_isImageItem($item);

            if (!$isImage && !$documentsReady) {
                // The Documents volume warning is already in $warnings.
                $linkedAssets['failed']++;
                continue;
            }

            try {
                $result = $isImage
                    ? $images->importFromField($item, $dryRun, keepInPlace: true)
                    : $images->importFile($item, $dryRun, keepInPlace: true);

                if (!empty($result['held'])) {
                    $held[ImageImportService::fileId($item) ?: count($held)] = true;
                } elseif ($result !== null) {
                    $this->_tallyAssetResult($linkedAssets, $result);

                    if (!empty($item['key']) && $result['id'] !== null) {
                        $assetIds[(string)$item['key']] = (int)$result['id'];
                    }

                    if (!empty($result['warning'])) {
                        $warnings[] = $result['warning'];
                    }
                } else {
                    $linkedAssets['failed']++;
                    if ($images->claimFailureReport($item)) {
                        $warnings[] = 'Could not import linked file "' . $this->_pageAssetItemLabel($item) . '" — see the Craft log for details.';
                    }
                }
            } catch (Throwable $e) {
                $linkedAssets['failed']++;
                if ($images->claimFailureReport($item)) {
                    $warnings[] = 'Could not import linked file "' . $this->_pageAssetItemLabel($item) . '": ' . $e->getMessage();
                }
                Craft::warning('ContentIQImporter: linked asset import failed: ' . $e->getMessage(), __METHOD__);
            }
        }

        return ['pageAssets' => $pageAssets, 'pageFiles' => $pageFiles, 'linkedAssets' => $linkedAssets, 'warnings' => $warnings, 'assetIds' => $assetIds, 'held' => count($held)];
    }

    /**
     * Whether a `linked_assets[]` / `files[]` item is an image, by its `mime`.
     * No mime means "not an image" (documents are the common case).
     *
     * @param array $item
     * @return bool
     */
    private function _isImageItem(array $item): bool
    {
        return str_starts_with(strtolower((string)($item['mime'] ?? '')), 'image/');
    }

    /**
     * Tells the images service which folders this page's galleries show, before
     * its files are filed. Folders are only looked up: one that doesn't exist
     * yet holds nothing.
     *
     * @param array $data    Decoded top-level JSON object for a single page.
     * @param array $targets From _preparePageAssetTargets().
     * @return void
     */
    private function _setGalleryFolders(array $data, array $targets): void
    {
        $images = ContentIQImporter::$plugin->images;
        // This page's own galleries never lock it out, sync row or not.
        $images->setOwnEntry($this->findExistingEntry($data)?->id);

        $galleryIds = $this->_resolveProtectedGalleryFolderIds(
            is_array($data['blocks'] ?? null) ? $data['blocks'] : [],
            $targets['pageFolder'],
            $targets['isSitemap'],
            true,
        );

        $images->setGalleryFolderIds($galleryIds);

        if ($galleryIds === []) {
            return;
        }

        $places    = [];
        $folderIds = [];

        foreach (is_array($data['assets'] ?? null) ? $data['assets'] : [] as $asset) {
            if (!is_array($asset) || !is_string($asset['key'] ?? null) || $asset['key'] === '') {
                continue;
            }

            // As _importPageAssets() files it.
            $path = !empty($asset['folder'])
                ? AssetFolderPath::withSubfolder($targets['pageFolder'], (string)$asset['folder'])
                : $targets['pageFolder'];

            $folderIds[$path] ??= (int)($images->resolveFolderByPath($path, true)?->id ?? 0);
            $places[$asset['key']][] = $folderIds[$path];
        }

        $images->setListedPlaces($places);
    }

    /**
     * R9 (Image Gallery folder mode, docs/assets.md, plan §4b) — computes the
     * page's "protected folder" set for `ImageImportService::setProtectedFolderIds()`.
     *
     * Scans `$blocks` for `image_gallery` blocks in `'folder'` source mode,
     * resolves each referenced ContentIQ folder name to its Craft
     * `VolumeFolder` id (same page-folder-plus-subfolder path a folder-mode
     * gallery's own `assets[]` items already filed into — see
     * `AssetFolderPath::withSubfolder()`), and returns the resulting ids.
     * Passed to `ImageImportService::setProtectedFolderIds()` BEFORE
     * `MatrixBuilder::build()` so `_relocateIfNeeded()` leaves a block image
     * (hero/card/text_and_media) alone when it already sits in one of these
     * folders — otherwise sitemap relocation would silently empty the
     * gallery, since the Craft `imageGallery` entry's folder mode renders by
     * folder membership, not by an explicit relation.
     *
     * No-op under `'flat'` (`$isSitemap` false) — folder mode itself doesn't
     * resolve there (`MatrixBuilder::_handleAssetFolder()` warns and leaves
     * the field null), so there is nothing to protect. Resolution uses
     * `ImageImportService::resolveFolderByPath()`, which mirrors every other
     * folder lookup in this plugin: read-only on `$dryRun`, so this never
     * creates a folder record on a preview; a not-yet-existing folder (e.g. a
     * folder-mode gallery with zero export-eligible images) simply resolves
     * to nothing, which is harmless — an empty gallery folder has nothing to
     * protect.
     *
     * Two documented residual limits (plan §4b/§9 R9), neither fixed here:
     * this is per-page only — an asset physically sitting in ANOTHER page's
     * gallery folder is still relocated, breaking that page's gallery; and
     * it is a no-op under `'flat'` sites, consistent with folder mode not
     * working there at all.
     *
     * @param array  $blocks     This page's `blocks[]` (pre hero/CTA split — only
     *                           `image_gallery` entries are inspected).
     * @param string $pageFolder This page's resolved folder path
     *                           (`_preparePageAssetTargets()`'s `pageFolder`).
     * @param bool   $isSitemap  `_preparePageAssetTargets()`'s `isSitemap`.
     * @param bool   $dryRun
     * @return int[] Craft VolumeFolder ids.
     */
    private function _resolveProtectedGalleryFolderIds(array $blocks, string $pageFolder, bool $isSitemap, bool $dryRun): array
    {
        if (!$isSitemap) {
            return [];
        }

        $folderIds = [];

        foreach ($blocks as $block) {
            if (!is_array($block) || ($block['type'] ?? '') !== 'image_gallery') {
                continue;
            }

            $fields = $block['fields'] ?? [];
            if (!is_array($fields) || ($fields['source'] ?? null) !== 'folder') {
                continue;
            }

            $folderName = is_string($fields['folder'] ?? null) ? trim($fields['folder']) : '';
            if ($folderName === '') {
                continue;
            }

            $fullPath = AssetFolderPath::withSubfolder($pageFolder, $folderName);
            $folder   = ContentIQImporter::$plugin->images->resolveFolderByPath($fullPath, $dryRun);

            if ($folder !== null) {
                $folderIds[] = $folder->id;
            }
        }

        return array_values(array_unique($folderIds));
    }

    /**
     * The folders the galleries on a page's entry show now. The export alone
     * isn't enough: its gallery may have changed since the page was last
     * synced, and an editor may have made their own.
     *
     * @param array      $data   Decoded top-level JSON object for a single page.
     * @param array      $config Merged contentiq config.
     * @param Entry|null $entry
     * @return int[]
     */
    private function _shownGalleryFolderIds(array $data, array $config, ?Entry $entry): array
    {
        $images  = ContentIQImporter::$plugin->images;
        $mapping = $entry !== null ? $images->getGalleryMapping() : null;

        if ($mapping === null) {
            return [];
        }

        $route   = $this->getContentTypeRoute($data['document']['content_type'] ?? null);
        $handles = array_unique(array_filter([$config['matrixField'] ?? 'contentBlocks', $route['blocksField'] ?? null]));
        $blocks  = [];

        foreach ($handles as $handle) {
            if ($entry->getFieldLayout()?->getFieldByHandle($handle) !== null) {
                $blocks = array_merge($blocks, $entry->getFieldValue($handle)->status(null)->type($mapping['type'])->all());
            }
        }

        return $images->galleryFolderIdsShownBy($blocks, $mapping);
    }

    /**
     * A human-readable label for a page asset/file item in a warning message
     * — prefers the ContentIQ `key` (stable, unique), falls back to
     * `filename`, then `'unknown'` for a genuinely malformed item.
     *
     * @param mixed $item Expected to be the raw wire item array; tolerant of
     *                    a malformed non-array value (the "not an array"
     *                    case that reaches this via _importPageAssets()'s
     *                    own guard).
     * @return string
     */
    private function _pageAssetItemLabel(mixed $item): string
    {
        if (!is_array($item)) {
            return 'unknown';
        }

        return (string)(($item['key'] ?? '') ?: ($item['filename'] ?? '') ?: 'unknown');
    }

    /**
     * Tallies one `ImageImportService::importFromField()`/`importFile()`
     * result into a created/reused/relocated/failed count quadruple.
     * `relocated` is a diagnostic subset of `reused` (a fresh download is
     * never relocated — it's already saved directly into the target
     * folder), not a mutually-exclusive bucket, so `created + reused` is
     * always the total successfully-resolved item count. `failed` is
     * incremented by the caller, not here — this is only ever called with a
     * non-null (i.e. successful) result.
     *
     * @param array{created: int, reused: int, relocated: int, failed: int} &$counts
     * @param array{id: int|null, filename: string, reused: bool, relocated: bool} $result
     * @return void
     */
    private function _tallyAssetResult(array &$counts, array $result): void
    {
        if (!empty($result['reused'])) {
            $counts['reused']++;

            if (!empty($result['relocated'])) {
                $counts['relocated']++;
            }

            return;
        }

        $counts['created']++;
    }

    /**
     * Resolves ContentIQ SEO data into a SEOmatic SeoSettings field value array.
     *
     * SEOmatic stores all SEO data in a single field (handle: 'seo') as a
     * structured array. String values go in metaGlobalVars; source flags and
     * asset IDs go in metaBundleSettings.
     *
     * @param array $seo     The seo object from the ContentIQ JSON.
     * @param array $config  Merged contentiq config.
     * @param bool  $dryRun
     * @param array &$result Result array, mutated to add a warning if the
     *                       og_image import carries one (see
     *                       ImageImportService's `warning` result key).
     * @return array<string, mixed>
     */
    private function _resolveSeoFields(array $seo, array $config, bool $dryRun, array &$result): array
    {
        $fieldHandle = $config['seoField'] ?? 'seo';

        $metaGlobalVars = [
            'seoTitle'       => (string)($seo['title'] ?? ''),
            'seoDescription' => (string)($seo['description'] ?? ''),
            'ogTitle'        => (string)($seo['og_title'] ?? ''),
            'ogDescription'  => (string)($seo['og_description'] ?? ''),
            'canonicalUrl'   => (string)($seo['canonical'] ?? ''),
        ];

        $metaBundleSettings = [
            'seoTitleSource'       => 'fromCustom',
            'seoDescriptionSource' => 'fromCustom',
        ];

        // og_image — import as asset and register in both seoImage and ogImage slots.
        $ogImageData = $seo['og_image'] ?? null;
        if (is_array($ogImageData) && !empty($ogImageData['url'])) {
            $imageResult = ContentIQImporter::$plugin->images->importFromField($ogImageData, $dryRun);
            $this->_warnImageFailed($ogImageData, $imageResult, $dryRun, $result);

            // Item-level context (a Step A self-heal drop, or a relocation
            // whose physical file wasn't found) — non-fatal, but must reach
            // the page report, not just the Craft log.
            if (!empty($imageResult['warning'])) {
                $result['warnings'][] = $imageResult['warning'];
            }

            if ($imageResult !== null && $imageResult['id'] !== null) {
                $metaBundleSettings['seoImageSource'] = 'fromAsset';
                $metaBundleSettings['seoImageIds']    = [$imageResult['id']];
                $metaBundleSettings['ogImageSource']  = 'fromAsset';
                $metaBundleSettings['ogImageIds']     = [$imageResult['id']];
            }
        }

        return [
            $fieldHandle => [
                'metaGlobalVars'     => $metaGlobalVars,
                'metaBundleSettings' => $metaBundleSettings,
            ],
        ];
    }

    /**
     * Resolves ContentIQ card data into Craft card field values.
     *
     * Card data is optional on the page; when absent or null, returns empty array
     * (skip writing). When present, writes all three fields: cardTitle (from title),
     * cardText (from summary), and cardImage (from image via ImageImportService).
     *
     * All three fields are always written when card data is present — null/empty
     * values clear the field — so re-imports propagate removals made in ContentIQ.
     *
     * @param array|null $card    The card object from document.card, or null if absent.
     * @param bool       $dryRun
     * @param array      &$result Result array, mutated to add a warning if the
     *                            card image import carries one (see
     *                            ImageImportService's `warning` result key).
     * @return array<string, mixed>
     */
    private function _resolveCardFields(?array $card, bool $dryRun, array &$result): array
    {
        // Card is absent or null — skip writing any card fields.
        if ($card === null || !is_array($card)) {
            return [];
        }

        $cardValues = [
            'cardTitle' => (string)($card['title'] ?? ''),
            'cardText'  => (string)($card['summary'] ?? ''), // ContentIQ calls this field "summary"
        ];

        // cardImage — from card.image via ImageImportService.importFromField().
        // Returns an array of asset IDs (or empty array if null/missing).
        $imageData = $card['image'] ?? null;
        if (is_array($imageData) && !empty($imageData['url'])) {
            $imageResult = ContentIQImporter::$plugin->images->importFromField($imageData, $dryRun);
            $this->_warnImageFailed($imageData, $imageResult, $dryRun, $result);

            // Item-level context (a Step A self-heal drop, or a relocation
            // whose physical file wasn't found) — non-fatal, but must reach
            // the page report, not just the Craft log.
            if (!empty($imageResult['warning'])) {
                $result['warnings'][] = $imageResult['warning'];
            }

            $cardValues['cardImage'] = ($imageResult !== null && $imageResult['id'] !== null)
                ? [$imageResult['id']]
                : [];
        } else {
            // No image, or image is null/empty — set empty array.
            $cardValues['cardImage'] = [];
        }

        return $cardValues;
    }

    /**
     * A field image that didn't arrive is reported, once per file.
     *
     * @param array      $image       The wire image object.
     * @param array|null $imageResult importFromField()'s return.
     */
    private function _warnImageFailed(array $image, ?array $imageResult, bool $dryRun, array &$result): void
    {
        // A failed download is null; anything else says for itself.
        if ($dryRun || $imageResult !== null) {
            return;
        }

        if (ContentIQImporter::$plugin->images->claimFailureReport($image)) {
            $result['warnings'][] = MatrixBuilder::imageFailedWarning($image);
        }
    }

    /**
     * Filters a field values array to only handles that exist on the given field layout.
     *
     * Any handle that does not exist on the layout is dropped and a warning is added
     * to the result. This prevents "Setting unknown property" exceptions when SEO or
     * other configured field handles are not present on the entry type.
     *
     * @param array            $fieldValues
     * @param \craft\models\FieldLayout|null $fieldLayout
     * @param array            &$result     Result array, mutated to add warnings.
     * @return array
     */
    private function _filterToValidFields(array $fieldValues, ?FieldLayout $fieldLayout, array &$result): array
    {
        if ($fieldLayout === null) {
            return $fieldValues;
        }

        $validHandles = array_map(
            fn(FieldInterface $f) => $f->handle,
            $fieldLayout->getCustomFields(),
        );

        $filtered = [];

        foreach ($fieldValues as $handle => $value) {
            if (in_array($handle, $validHandles, true)) {
                $filtered[$handle] = $value;
            } else {
                $result['warnings'][] = "Field handle '{$handle}' not found on entry type field layout — skipped.";
                Craft::warning("ContentIQImporter: field '{$handle}' skipped (not in field layout).", __METHOD__);
            }
        }

        return $filtered;
    }

    /**
     * Builds the hero field value(s) from a ContentIQ hero block, in whichever
     * shape the destination entry type actually uses.
     *
     * §7.5 — two shapes are both live in production, on the same entry type
     * name, at different sites:
     *
     *   ContentBlock shape (pages/homepage in the Craft Starter, and fish's
     *   article): a single craft\fields\ContentBlock field (handle 'hero')
     *   wrapping the inner fields, alongside a sibling 'enableHero' lightswitch:
     *     [
     *       'enableHero' => true,
     *       'hero' => ['fields' => [
     *         'heading'       => '<h1>…</h1>',          // CKEditor
     *         'richText'      => '<h2>…</h2><p>…</p>',  // subheading + body
     *         'desktopImage'  => [$assetId],            // Assets
     *         'mobileImage'   => [$assetId],             // Assets (optional)
     *         'actionButtons' => [...],                  // Matrix of actionButton entries
     *         'heroStyle'     => 'textImage',            // Dropdown: textImage|textOnly
     *         'heroMediaMode' => 'singleImage',          // Dropdown: singleImage|carousel
     *         'heroCarouselDesktopImages' => [$assetId, …],  // Assets (many)
     *         'heroCarouselMobileImages'  => [$assetId, …],  // Assets (many)
     *       ]],
     *     ]
     *
     *   Flat shape (article/caseStudy/team in the Craft Starter, groves, and
     *   lucia — verified against config/project/entryTypes/): the same fields
     *   sit directly on the entry under their own handles, no wrapper field,
     *   alongside their own 'enableHero' lightswitch:
     *     [
     *       'enableHero'      => true,
     *       'heroTitle'       => '<h1>…</h1>',
     *       'heroRichText'    => '<h2>…</h2><p>…</p>',
     *       'heroDesktopImage'=> [$assetId],
     *       'heroMobileImage' => [$assetId],
     *       'heroActionButtons' => [...],
     *     ]
     *
     *   heroStyle and the carousel fields (heroMediaMode / heroCarouselDesktopImages /
     *   heroCarouselMobileImages) are ContentBlock-shape only (§7.5 flat sites predate
     *   them and have no flat handles) — see _buildHeroInnerFields().
     *
     * Which shape to emit is decided by _detectHeroShape() probing
     * $targetFieldLayout — never assumed. The inner field VALUES are shape-
     * agnostic and built once by _buildHeroInnerFields(); only the handles
     * (and whether they're nested under 'hero') differ per shape.
     *
     * Returns null when no mappable inner fields are found.
     *
     * @param array            $heroBlock         ContentIQ hero block (the full block object).
     * @param bool             $dryRun
     * @param FieldLayout|null $targetFieldLayout The destination entry type's field layout.
     *                                             Null falls back to the ContentBlock shape.
     * @param array            &$result           Result array, mutated to add a warning if a
     *                                             hero image import carries one. Defaults to a
     *                                             throwaway array so existing 3-arg callers
     *                                             (e.g. tests/run-transforms.php's shape probes)
     *                                             keep working unchanged.
     * @param array            $config            Merged contentiq config — only the hero carousel
     *                                             handle keys are read (see _buildHeroInnerFields());
     *                                             empty falls back to the Starter-convention handles.
     * @return array<string, mixed>|null
     */
    private function _buildHeroField(array $heroBlock, bool $dryRun, ?FieldLayout $targetFieldLayout = null, array &$result = [], array $config = []): ?array
    {
        // The 'hero' ContentBlock field has its own (nested) field layout, distinct
        // from $targetFieldLayout (the page/homepage entry type's layout). heroStyle
        // lives on that nested layout, so it's resolved here and passed down —
        // see _buildHeroInnerFields()'s $heroInnerLayout param for why.
        $heroContentBlockField = $targetFieldLayout?->getFieldByHandle('hero');
        $heroInnerLayout = $heroContentBlockField instanceof ContentBlock
            ? $heroContentBlockField->getFieldLayout()
            : null;

        $isFlat = $this->_detectHeroShape($targetFieldLayout) === 'flat';

        $innerFields = $this->_buildHeroInnerFields($heroBlock, $dryRun, $heroInnerLayout, $result, $config, $isFlat);

        if (empty($innerFields)) {
            return null;
        }

        if ($isFlat) {
            // Flat handles directly on the entry — 'heading' → 'heroTitle', etc.
            $flatHandles = [
                'heading'       => 'heroTitle',
                'richText'      => 'heroRichText',
                'desktopImage'  => 'heroDesktopImage',
                'mobileImage'   => 'heroMobileImage',
                'actionButtons' => 'heroActionButtons',
            ];

            $flatValues = ['enableHero' => true];

            foreach ($flatHandles as $innerKey => $flatHandle) {
                if (array_key_exists($innerKey, $innerFields)) {
                    $flatValues[$flatHandle] = $innerFields[$innerKey];
                }
            }

            return $flatValues;
        }

        // hero is a ContentBlock field (handle override on heroContent).
        // enableHero is a separate lightswitch on the entry type.
        return [
            'enableHero' => true,
            'hero' => [
                'fields' => $innerFields,
            ],
        ];
    }

    /**
     * Builds the inner field values for a hero ContentBlock.
     *
     * Used by _buildHeroField for both pages and homepage (same ContentBlock).
     * Inner field handles:
     *   heading      → CKEditor (Page Heading H1, handle override)
     *   richText     → CKEditor (subheading + body)
     *   desktopImage → Assets
     *   actionButtons → Matrix of actionButton entries
     *   heroStyle    → Dropdown (textImage/textOnly)
     *   heroMediaMode / heroCarouselDesktopImages / heroCarouselMobileImages → carousel (handles
     *                  overridable via config heroMediaModeField / heroCarouselDesktopField /
     *                  heroCarouselMobileField)
     *
     * The carousel handles get the same layout guard as heroStyle (same
     * UnknownPropertyException trap, below). `media_mode` is whitelisted
     * (singleImage|carousel, default singleImage). In carousel mode each item of
     * `carousel_images` / `carousel_mobile_images` goes through
     * ImageImportService::importFromField() exactly like `image` and the ids are
     * written in payload order (nulls skipped); `image`/`mobile_image` are left as
     * the (empty) payload dictates — same as textOnly. If the mode or either
     * carousel field is missing from a KNOWN layout, ONE warning names the missing
     * handle(s) and the hero falls back to single-image behaviour. hero_style
     * textOnly imports no carousel images whatever the mode. The flat shape has no
     * carousel support (warns instead).
     *
     * heroStyle is only added when $heroInnerLayout is null (caller couldn't resolve
     * the 'hero' ContentBlock field's own nested layout, e.g. flat-shape sites — see
     * _buildHeroField()) or that layout actually has the field. Older starter-based
     * sites predating heroStyle don't have it anywhere in their project config, and
     * setting an unrecognised handle on the nested ContentBlock element throws
     * yii\base\UnknownPropertyException, which Craft's own save path does NOT catch
     * (craft\fields\ContentBlock::_createContentBlockFromSerializedData() only
     * catches InvalidFieldException) — so this guard is load-bearing, not defensive
     * dead code.
     *
     * @param array            $heroBlock      Raw hero block from the JSON.
     * @param bool             $dryRun
     * @param FieldLayout|null $heroInnerLayout The 'hero' ContentBlock field's own
     *                                          (nested) field layout. Null skips the
     *                                          heroStyle guard (assume present).
     * @param array            &$result        Result array, mutated to add a warning if the
     *                                         desktop/mobile image import carries one. Defaults
     *                                         to a throwaway array so existing 3-arg callers
     *                                         (e.g. tests/run-transforms.php's shape probes)
     *                                         keep working unchanged.
     * @param array            $config         Merged contentiq config (carousel handle overrides).
     * @param bool             $isFlat         True when the destination uses the flat hero shape —
     *                                         carousel is unsupported there and nothing is imported.
     * @return array Inner fields array (empty if nothing to set).
     */
    private function _buildHeroInnerFields(array $heroBlock, bool $dryRun, ?FieldLayout $heroInnerLayout = null, array &$result = [], array $config = [], bool $isFlat = false): array
    {
        $fields      = $heroBlock['fields'] ?? [];
        $innerFields = [];

        // Optional eyebrow line (schema 1.8.0): a plain-text paragraph rendered
        // immediately above the heading, in the heading's own CKEditor field.
        $eyebrowHtml = '';
        if (isset($fields['eyebrow']) && is_string($fields['eyebrow']) && trim($fields['eyebrow']) !== '') {
            $eyebrowText = htmlspecialchars($fields['eyebrow'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $eyebrowHtml = "<p><span class=\"eyebrows\">{$eyebrowText}</span></p>";
        }

        // heading → <h1> CKEditor HTML
        if (isset($fields['heading'])) {
            $heading = $fields['heading'];

            if (is_array($heading) && isset($heading['text'])) {
                $level = max(1, min(6, (int)($heading['level'] ?? 1)));
                $inner = isset($heading['content']) && is_array($heading['content'])
                    ? ContentIQImporter::$plugin->nodes->renderInlineContent($heading['content'])
                    : htmlspecialchars((string)$heading['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $innerFields['heading'] = "{$eyebrowHtml}<h{$level}>{$inner}</h{$level}>";
            } elseif (is_string($heading) && $heading !== '') {
                $text = htmlspecialchars($heading, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $innerFields['heading'] = "{$eyebrowHtml}<h1>{$text}</h1>";
            }
        }

        // Eyebrow with no usable heading: keep the line on its own in the heading field.
        if ($eyebrowHtml !== '' && !isset($innerFields['heading'])) {
            $innerFields['heading'] = $eyebrowHtml;
        }

        // richText → optional subheading + body text.
        $richTextParts = [];

        if (isset($fields['subheading'])) {
            $sub = $fields['subheading'];
            if (is_array($sub) && isset($sub['text']) && $sub['text'] !== '') {
                $subLevel = max(2, min(6, (int)($sub['level'] ?? 2)));
                $inner    = isset($sub['content']) && is_array($sub['content'])
                    ? ContentIQImporter::$plugin->nodes->renderInlineContent($sub['content'])
                    : htmlspecialchars((string)$sub['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $richTextParts[] = "<h{$subLevel}>{$inner}</h{$subLevel}>";
            }
        }

        if (isset($fields['body']) && is_string($fields['body']) && $fields['body'] !== '') {
            $escaped = htmlspecialchars($fields['body'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $richTextParts[] = "<p>{$escaped}</p>";
        }

        if (!empty($richTextParts)) {
            $innerFields['richText'] = implode('', $richTextParts);
        }

        // desktopImage — primary image.
        if (isset($fields['image']) && is_array($fields['image']) && !empty($fields['image']['url'])) {
            $imageResult = ContentIQImporter::$plugin->images->importFromField($fields['image'], $dryRun);
            $this->_warnImageFailed($fields['image'], $imageResult, $dryRun, $result);

            // Item-level context (a Step A self-heal drop, or a relocation
            // whose physical file wasn't found) — non-fatal, but must reach
            // the page report, not just the Craft log.
            if (!empty($imageResult['warning'])) {
                $result['warnings'][] = $imageResult['warning'];
            }

            $innerFields['desktopImage'] = ($imageResult !== null && $imageResult['id'] !== null)
                ? [$imageResult['id']]
                : [];
        }

        // mobileImage — optional mobile-specific hero image.
        if (isset($fields['mobile_image']) && is_array($fields['mobile_image']) && !empty($fields['mobile_image']['url'])) {
            $imageResult = ContentIQImporter::$plugin->images->importFromField($fields['mobile_image'], $dryRun);
            $this->_warnImageFailed($fields['mobile_image'], $imageResult, $dryRun, $result);

            if (!empty($imageResult['warning'])) {
                $result['warnings'][] = $imageResult['warning'];
            }

            $innerFields['mobileImage'] = ($imageResult !== null && $imageResult['id'] !== null)
                ? [$imageResult['id']]
                : [];
        }

        // Carousel — media_mode whitelist (default singleImage, garbage → default).
        // A hero_style 'video' hero is always single-image (the hero image is the
        // video's poster), whatever the wire media_mode says — and that holds on
        // the textImage fallback below too, so no carousel fields are touched.
        $isVideoStyle = ($fields['hero_style'] ?? null) === 'video';
        $mediaMode    = !$isVideoStyle && in_array($fields['media_mode'] ?? null, ['singleImage', 'carousel'], true)
            ? $fields['media_mode']
            : 'singleImage';
        $modeHandle    = (string)($config['heroMediaModeField'] ?? 'heroMediaMode');
        $desktopHandle = (string)($config['heroCarouselDesktopField'] ?? 'heroCarouselDesktopImages');
        $mobileHandle  = (string)($config['heroCarouselMobileField'] ?? 'heroCarouselMobileImages');

        // Null layout = unknown → assume present (same rule as heroStyle).
        $hasHandle = static fn(string $h): bool => $heroInnerLayout === null || $heroInnerLayout->getFieldByHandle($h) !== null;

        $carouselActive = false;
        if ($mediaMode === 'carousel' && $isFlat) {
            $result['warnings'][] = "Hero media_mode is 'carousel' but this entry type uses the flat hero shape, which has no carousel support; carousel images were skipped.";
        } elseif ($mediaMode === 'carousel') {
            $missing = array_values(array_filter(
                [$modeHandle, $desktopHandle, $mobileHandle],
                static fn(string $h): bool => !$hasHandle($h),
            ));
            if ($missing !== []) {
                $result['warnings'][] = "Hero media_mode is 'carousel' but the hero field is missing " . implode(', ', $missing) . '; carousel images were skipped and the hero falls back to single-image mode.';
            } else {
                $carouselActive = true;
            }
        }

        // hero_style textOnly means no images at all, whatever the media mode.
        if ($carouselActive && ($fields['hero_style'] ?? null) !== 'textOnly') {
            $desktopIds = $this->_importHeroCarouselImages($fields['carousel_images'] ?? null, $dryRun, $result);
            $mobileIds  = $this->_importHeroCarouselImages($fields['carousel_mobile_images'] ?? null, $dryRun, $result);

            if ($desktopIds !== []) {
                $innerFields[$desktopHandle] = $desktopIds;
            }
            if ($mobileIds !== []) {
                $innerFields[$mobileHandle] = $mobileIds;
            }
        }

        // Hero video (hero_style 'video'; Royal Hotel model — desktop + mobile
        // video, desktop + mobile poster frame). Resolved here, before heroStyle
        // is written, because an unusable Desktop Video downgrades the style to
        // textImage. Every failure is non-fatal: page warning(s), never a failed sync.
        $videoHandles = [
            'desktopVideo'       => (string)($config['heroDesktopVideoField'] ?? 'desktopVideo'),
            'mobileVideo'        => (string)($config['heroMobileVideoField'] ?? 'mobileVideo'),
            'desktopPosterFrame' => (string)($config['heroDesktopPosterField'] ?? 'desktopPosterFrame'),
            'mobilePosterFrame'  => (string)($config['heroMobilePosterField'] ?? 'mobilePosterFrame'),
        ];
        $videoValues = null; // role => value; null = no usable video (fall back to textImage)
        if ($isVideoStyle) {
            $videoValues = $this->_importHeroVideos(
                $fields['video'] ?? null,
                $videoHandles,
                $hasHandle($videoHandles['desktopVideo']) && $hasHandle('heroStyle') && !$isFlat,
                $hasHandle,
                $dryRun,
                ((int)($config['maxHeroVideoBytes'] ?? 0)) > 0 ? (int)$config['maxHeroVideoBytes'] : 50 * 1024 * 1024,
                $result,
            );
        }

        // actionButtons — Matrix of actionButton entries with Hyper fields.
        $buttons = $fields['buttons'] ?? [];
        if (!empty($buttons) && is_array($buttons)) {
            $actionButtonsData = [];
            $btnCounter = 0;

            foreach ($buttons as $button) {
                // ContentIQ hero buttons use 'text' for the display label.
                $label  = (string)($button['text'] ?? $button['label'] ?? '');
                $url    = (string)($button['url'] ?? '');
                $target = $button['target'] ?? null;
                $assetId = ContentIQImporter::$plugin->nodes->assetIdForKey($button['asset'] ?? null);

                if ($label === '' && $url === '' && empty($button['asset'])) {
                    continue;
                }

                $actionButtonsData['new' . (++$btnCounter)] = [
                    'type'   => 'actionButton',
                    'fields' => [
                        'actionButton' => [
                            LinkHelper::hyperButtonLink($label, $url, $target, $assetId),
                        ],
                    ],
                ];
            }

            if (!empty($actionButtonsData)) {
                $innerFields['actionButtons'] = $actionButtonsData;
            }
        }

        // heroStyle — whitelist-validated Dropdown. Set explicitly whenever the hero
        // block carries other real content (whole-page-replace sync model — an
        // explicit default beats relying on Craft's own field default), unless the
        // destination layout is known and doesn't have the field. Skipped for a
        // genuinely empty hero block so _buildHeroField()'s empty($innerFields)
        // check still treats it as "nothing to set" (untouched), as before.
        if (
            (!empty($innerFields) || $videoValues !== null) &&
            ($heroInnerLayout === null || $heroInnerLayout->getFieldByHandle('heroStyle') !== null)
        ) {
            $heroStyle = $fields['hero_style'] ?? null;
            $innerFields['heroStyle'] = in_array($heroStyle, ['textImage', 'textOnly'], true)
                ? $heroStyle
                : ($videoValues !== null ? 'video' : 'textImage');
        }

        // The four video/poster fields: the picked assets, or cleared ([]) on
        // every other style (and on the textImage fallback) so a switch away
        // from video leaves no stale pick. Same presence rule as the download
        // decision above ($hasHandle: a null layout counts as present), so
        // heroStyle 'video' always carries its desktop asset.
        if ((!empty($innerFields) || $videoValues !== null) && !$isFlat) {
            foreach ($videoHandles as $role => $handle) {
                if ($hasHandle($handle)) {
                    $value = $videoValues[$role] ?? null;
                    $innerFields[$handle] = is_int($value) ? [$value] : (is_array($value) ? $value : []);
                }
            }
        }

        // heroMediaMode is written explicitly on every sync (like heroStyle), and any
        // carousel field not filled above is set to [] so a switch back to single
        // image clears stale picks. Same emptiness gate as heroStyle; ContentBlock
        // shape only.
        if ((!empty($innerFields) || $videoValues !== null) && !$isFlat) {
            if ($hasHandle($modeHandle)) {
                $innerFields[$modeHandle] = $carouselActive ? 'carousel' : 'singleImage';
            }
            foreach ([$desktopHandle, $mobileHandle] as $carouselHandle) {
                if (!array_key_exists($carouselHandle, $innerFields) && $hasHandle($carouselHandle)) {
                    $innerFields[$carouselHandle] = [];
                }
            }
        }

        return $innerFields;
    }

    /**
     * Imports the videos and poster frames for a hero_style 'video' hero.
     *
     * Wire `video` = `{desktop: V, mobile: V|null}`, each V the Text & Media
     * video shape `{source:'asset', asset:{key,url,mime,filename}|null, url:null,
     * poster: {key,url,alt,...}|null}`. Readers key on `.asset`, never on
     * `mobile` truthiness: a mobile-poster-only hero sends
     * `mobile: {asset: null, poster: X}`. Only `asset` and `poster` are read.
     *
     * Files go through ImageImportService::importFromField() (images volume,
     * page folder, key-idempotent); each video file gets its own per-call
     * `maxHeroVideoBytes` cap. Posters use the normal image path.
     *
     * - Desktop Video unusable (layout lacks the handle, `desktop.asset` null,
     *   download failed/oversize) → returns null (caller writes textImage and
     *   clears all four fields) with one page warning.
     * - Mobile Video failure → dropped, one warning (video only); its poster
     *   frame is still imported. A poster that fails → [] plus a warning.
     *
     * @param mixed                $video         The wire `video` value.
     * @param array<string,string> $handles       role => layout handle.
     * @param bool                 $capable       Hero layout has desktopVideo + heroStyle (non-flat).
     * @param callable             $hasHandle     fn(string): bool layout probe (null layout = present).
     * @param bool                 $dryRun
     * @param int                  $maxBytes      Per-file video cap in bytes.
     * @param array                &$result       Page result, mutated with warnings.
     * @return array<string,int|true|int[]>|null role => asset id (desktopVideo may be true on a dry run;
     *     mobileVideo is omitted when absent/dropped; posters are id arrays) or null = fall back.
     */
    private function _importHeroVideos(mixed $video, array $handles, bool $capable, callable $hasHandle, bool $dryRun, int $maxBytes, array &$result): ?array
    {
        $title = (string)($result['title'] ?? $result['slug'] ?? 'this page');
        $warn  = static function(string $message) use (&$result): void {
            if (!in_array($message, $result['warnings'] ?? [], true)) {
                $result['warnings'][] = $message;
            }
        };

        if (!$capable) {
            $warn("Page \"{$title}\": hero style is Video but the hero field has no '{$handles['desktopVideo']}' (or heroStyle) field (older starter, or the flat hero shape) — the hero was imported as Text & Image.");

            return null;
        }

        $video   = is_array($video) ? $video : [];
        $desktop = is_array($video['desktop'] ?? null) ? $video['desktop'] : [];
        $mobile  = is_array($video['mobile'] ?? null) ? $video['mobile'] : [];
        $images  = ContentIQImporter::$plugin->images;
        $capMiB  = round($maxBytes / 1048576, 1);

        // Imports one video file; returns [id|true|null, reasonIfFailed].
        $importVideo = function(mixed $asset) use ($images, $dryRun, $maxBytes, $capMiB, $warn): array {
            $import = $images->importFromField($asset, $dryRun, null, $maxBytes);

            if ($dryRun && $import !== null) {
                return [true, null];
            }

            if ($import === null || $import['id'] === null) {
                $size = isset($asset['size']) && is_numeric($asset['size']) ? (float)$asset['size'] : null;

                return [null, $size !== null && $size > $maxBytes
                    ? 'it is ' . round($size / 1048576, 1) . " MiB, over the maxHeroVideoBytes limit of {$capMiB} MiB"
                    : "the download failed, it is over the maxHeroVideoBytes limit ({$capMiB} MiB), or the volume rejected the file type"];
            }

            // Surface item-level notes (e.g. self-heal drops) like every other importFromField caller.
            if (!empty($import['warning'])) {
                $warn((string)$import['warning']);
            }

            return [(int)$import['id'], null];
        };

        // Desktop Video — required.
        $dAsset = $desktop['asset'] ?? null;

        if (!is_array($dAsset) || empty($dAsset['url'])) {
            $warn("Page \"{$title}\": hero style is Video but no Desktop Video file was supplied — the hero was imported as Text & Image.");

            return null;
        }

        [$dId, $dWhy] = $importVideo($dAsset);

        if ($dId === null) {
            $name = (string)($dAsset['filename'] ?? $dAsset['key'] ?? $dAsset['url']);
            $warn("Page \"{$title}\": hero Desktop Video \"{$name}\" could not be imported ({$dWhy}) — the hero was imported as Text & Image.");

            return null;
        }

        $out = ['desktopVideo' => $dId];

        // Mobile Video — optional; failure drops the video only.
        $mAsset = $mobile['asset'] ?? null;

        if (is_array($mAsset) && !empty($mAsset['url'])) {
            $name = (string)($mAsset['filename'] ?? $mAsset['key'] ?? $mAsset['url']);

            if (!$hasHandle($handles['mobileVideo'])) {
                $warn("Page \"{$title}\": hero Mobile Video \"{$name}\" was skipped — the hero field has no '{$handles['mobileVideo']}' field; the Desktop Video plays at every viewport.");
            } else {
                [$mId, $mWhy] = $importVideo($mAsset);

                if ($mId === null) {
                    $warn("Page \"{$title}\": hero Mobile Video \"{$name}\" could not be imported ({$mWhy}) — it was dropped; the Desktop Video plays at every viewport.");
                } else {
                    $out['mobileVideo'] = $mId;
                }
            }
        }

        // Poster frames — normal image path; missing/failed → [].
        foreach (['desktopPosterFrame' => $desktop['poster'] ?? null, 'mobilePosterFrame' => $mobile['poster'] ?? null] as $role => $poster) {
            $out[$role] = [];

            if (!is_array($poster) || empty($poster['url'])) {
                continue;
            }

            if (!$hasHandle($handles[$role])) {
                $warn("Page \"{$title}\": hero poster frame was skipped — the hero field has no '{$handles[$role]}' field.");

                continue;
            }

            $import = $images->importFromField($poster, $dryRun);

            if (!empty($import['warning'])) {
                $warn((string)$import['warning']);
            }

            if ($import !== null && $import['id'] !== null) {
                $out[$role] = [(int)$import['id']];
            } elseif (!$dryRun) {
                $warn("Page \"{$title}\": hero poster frame \"" . (string)($poster['filename'] ?? $poster['key'] ?? $poster['url']) . '" could not be imported — the hero was left without that poster frame.');
            }
        }

        return $out;
    }

    /**
     * Imports a hero carousel image list through ImageImportService::importFromField()
     * (same path, folder, dedupe and dry-run behaviour as the single hero image).
     * Returns asset ids in payload order; items without a URL or that fail to
     * resolve are skipped. Item-level warnings reach the page report.
     *
     * @param mixed $items  The raw `carousel_images` / `carousel_mobile_images` value.
     * @param bool  $dryRun
     * @param array &$result Result array, mutated with item warnings.
     * @return int[]
     */
    private function _importHeroCarouselImages(mixed $items, bool $dryRun, array &$result): array
    {
        if (!is_array($items)) {
            return [];
        }

        $ids = [];
        foreach ($items as $item) {
            if (!is_array($item) || empty($item['url'])) {
                continue;
            }

            $imageResult = ContentIQImporter::$plugin->images->importFromField($item, $dryRun);
            $this->_warnImageFailed($item, $imageResult, $dryRun, $result);

            if (!empty($imageResult['warning'])) {
                $result['warnings'][] = $imageResult['warning'];
            }

            if ($imageResult !== null && $imageResult['id'] !== null) {
                $ids[] = $imageResult['id'];
            }
        }

        return $ids;
    }

    /**
     * Builds the "Label\nnote" line groups behind `$result['blockNotes']`
     * (contentiq_entry_syncs.notes, the CP sync report and the entry sidebar
     * widget). When the page carries `document.notes`, a leading "Page\nnote"
     * group comes first; one group per block with non-empty notes follows.
     * Callers join the groups with "\n\n".
     *
     * @param array   $data   Decoded top-level JSON object for the page.
     * @param array[] $blocks The page's blocks[] (hero included).
     * @return string[]
     */
    private function _collectNoteLines(array $data, array $blocks): array
    {
        $noteLines = [];

        $pageNotes = $this->_pageNotes($data);
        if ($pageNotes !== '') {
            $noteLines[] = "Page\n" . $pageNotes;
        }

        $acronyms = ['usp' => 'USP', 'faq' => 'FAQ', 'cta' => 'CTA'];
        foreach ($blocks as $block) {
            $note = $block['notes'] ?? '';
            if (is_string($note) && trim($note) !== '') {
                $blockType  = $block['type'] ?? 'unknown';
                $blockLabel = ucwords(str_replace('_', ' ', $blockType));
                $blockLabel = strtr($blockLabel, array_combine(
                    array_map('ucfirst', array_keys($acronyms)),
                    array_values($acronyms),
                ));
                $noteLines[] = $blockLabel . "\n" . trim($note);
            }
        }

        return $noteLines;
    }

    /**
     * The page-level `document.notes` text, trimmed; '' when absent/non-string.
     * Handed to MatrixBuilder::build() to be prepended to every outer block
     * entry's contentiqNotes.
     *
     * @param array $data Decoded top-level JSON object for the page.
     * @return string
     */
    private function _pageNotes(array $data): string
    {
        $notes = $data['document']['notes'] ?? null;

        return is_string($notes) ? trim($notes) : '';
    }

    /**
     * Logs detailed validation errors from an element's field values for debugging.
     *
     * Recursively surfaces errors from nested Matrix entries that would otherwise
     * only appear as a generic "Validation errors found in N nested entries" message.
     *
     * @param \craft\base\Element $element
     * @param string              $prefix
     * @return void
     */
    private function _logNestedErrors(\craft\base\Element $element, string $prefix = ''): void
    {
        foreach ($element->getErrors() as $attribute => $errors) {
            foreach ($errors as $error) {
                Craft::error("{$prefix}[{$attribute}] {$error}", __METHOD__);
            }
        }

        // Recurse into nested Matrix field entries via cached results.
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (!$field instanceof \craft\fields\Matrix) {
                continue;
            }

            $handle = $field->handle;
            $value  = $element->getFieldValue($handle);

            if (!method_exists($value, 'getCachedResult')) {
                continue;
            }

            $innerEntries = $value->getCachedResult() ?? [];

            foreach ($innerEntries as $innerEntry) {
                if (!($innerEntry instanceof \craft\base\Element) || !$innerEntry->hasErrors()) {
                    continue;
                }

                $typeHandle = $innerEntry->getType()->handle ?? 'unknown';
                Craft::error("{$prefix}  Nested [{$handle}/{$typeHandle}]:", __METHOD__);
                $this->_logNestedErrors($innerEntry, $prefix . '    ');
            }
        }
    }

    /**
     * Counts how many SEO metaGlobalVars values are non-empty.
     *
     * @param array $fieldValues Filtered field values after layout check.
     * @param array $config      Merged contentiq config.
     * @return int
     */
    private function _countSeoFields(array $fieldValues, array $config): int
    {
        $fieldHandle = $config['seoField'] ?? 'seo';
        $seoValue    = $fieldValues[$fieldHandle] ?? null;

        if (!is_array($seoValue)) {
            return 0;
        }

        $count = 0;

        foreach ($seoValue['metaGlobalVars'] ?? [] as $value) {
            if ($value !== '' && $value !== null) {
                $count++;
            }
        }

        // Count image if present.
        if (!empty($seoValue['metaBundleSettings']['seoImageIds'])) {
            $count++;
        }

        return $count;
    }

    /**
     * Loads the existing top-level block map for an owner entry: payload
     * block `id` => nested Matrix element id, from contentiq_block_syncs.
     *
     * Only consulted when preserveBlockIdentity is on. Passed straight into
     * MatrixBuilder::build(), which reuses a mapped element id as a block's
     * Matrix key (UPDATE in place) instead of 'new*' (recreate) — see
     * MatrixBuilder::build()'s docblock. Never throws — a lookup failure
     * (e.g. the table not yet migrated) just falls back to the standard
     * 'new*' recreate behaviour for every block, same as today.
     *
     * @param int $ownerElementId
     * @return array<string, int>
     */
    private function _loadBlockSyncMap(int $ownerElementId): array
    {
        try {
            $rows = (new Query())
                ->select(['block_id', 'nested_element_id'])
                ->from('{{%contentiq_block_syncs}}')
                ->where(['owner_element_id' => $ownerElementId])
                ->all();
        } catch (Throwable $e) {
            Craft::warning("ContentIQImporter: failed to load block sync map for owner {$ownerElementId}: " . $e->getMessage(), __METHOD__);

            return [];
        }

        $map = [];

        foreach ($rows as $row) {
            $map[(string)$row['block_id']] = (int)$row['nested_element_id'];
        }

        return $map;
    }

    /**
     * Records the contentiq_block_syncs mapping for an owner entry after a
     * successful save, when preserveBlockIdentity is on.
     *
     * Zips MatrixBuilder::build()'s `blockKeyConsumption` (emitted Matrix key
     * => payload block id(s) it represents, in emission order) against the
     * owner's saved top-level blocks in the SAME order — Craft preserves the
     * order the Matrix keys were provided in — to recover each consumed
     * block id's real nested element id (a freshly-created 'new*' block gets
     * its real id here too, so the NEXT sync can match it). Upserts
     * (owner_element_id, block_id) => that id for each. Stale rows for block
     * ids no longer produced this run are pruned (block removed from the
     * payload, or the whole matrix was rebuilt from scratch because nothing
     * matched — e.g. an older-format payload with no stable ids at all).
     *
     * Bookkeeping only — must never fail the page. Every error is caught and
     * logged as a warning; the next sync simply rebuilds from scratch, which
     * is the safe (if less efficient) fallback this whole feature already
     * uses whenever identity can't be established.
     *
     * @param Entry  $owner               The just-saved owner entry (existing or newly created).
     * @param array<string|int, string[]> $blockKeyConsumption Emitted key => payload block id(s), from MatrixBuilder::build().
     * @param string $matrixHandle        The contentBlocks Matrix field handle.
     * @return void
     */
    private function _recordBlockSyncMap(Entry $owner, array $blockKeyConsumption, string $matrixHandle): void
    {
        if (!$owner->id) {
            return;
        }

        try {
            $savedBlocks  = $owner->getFieldValue($matrixHandle)->status(null)->all();
            $consumedSets = array_values($blockKeyConsumption);
            $seenBlockIds = [];
            $db           = Craft::$app->getDb();
            $now          = Db::prepareDateForDb(new \DateTime());

            foreach ($savedBlocks as $i => $savedBlock) {
                $blockIds = $consumedSets[$i] ?? [];

                if (empty($blockIds)) {
                    continue;
                }

                $nestedElementId = (int)$savedBlock->id;

                if ($nestedElementId <= 0) {
                    continue;
                }

                foreach ($blockIds as $blockId) {
                    $seenBlockIds[] = $blockId;

                    $exists = (new Query())
                        ->from('{{%contentiq_block_syncs}}')
                        ->where(['owner_element_id' => $owner->id, 'block_id' => $blockId])
                        ->exists();

                    if ($exists) {
                        $db->createCommand()->update(
                            '{{%contentiq_block_syncs}}',
                            ['nested_element_id' => $nestedElementId, 'dateUpdated' => $now],
                            ['owner_element_id' => $owner->id, 'block_id' => $blockId],
                        )->execute();
                    } else {
                        $db->createCommand()->insert('{{%contentiq_block_syncs}}', [
                            'owner_element_id'  => $owner->id,
                            'block_id'          => $blockId,
                            'nested_element_id' => $nestedElementId,
                            'dateCreated'       => $now,
                            'dateUpdated'       => $now,
                        ])->execute();
                    }
                }
            }

            // Prune stale rows: block ids mapped before that this run didn't
            // reproduce — the block was removed, or every block this run
            // recreated from scratch because none of them matched.
            if (!empty($seenBlockIds)) {
                $db->createCommand()->delete('{{%contentiq_block_syncs}}', [
                    'and',
                    ['owner_element_id' => $owner->id],
                    ['not in', 'block_id', $seenBlockIds],
                ])->execute();
            } else {
                $db->createCommand()->delete('{{%contentiq_block_syncs}}', [
                    'owner_element_id' => $owner->id,
                ])->execute();
            }
        } catch (Throwable $e) {
            Craft::warning("ContentIQImporter: failed to record block sync map for owner {$owner->id}: " . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Zips an array keyed exactly like MatrixBuilder::build()'s matrixData/
     * blockKeyConsumption (emission order) against a saved list of nested
     * Matrix elements in that SAME order, recovering "which key produced
     * which saved element" — Craft preserves Matrix key emission order, so
     * position is the only signal available; MatrixBuilder never records a
     * key => element mapping itself. Only $keyed's KEY ORDER matters —
     * values are ignored.
     *
     * Mirrors the positional zip {@see _recordBlockSyncMap()} already does
     * between blockKeyConsumption and an owner's saved top-level blocks
     * (there, by array index rather than a returned map, since it only needs
     * the resulting id, not the key itself) — factored out here as a
     * standalone helper because {@see _writeNestedActionButtons()} needs it
     * at TWO levels: outer Matrix key => saved top-level block, and (for a
     * Text block's second column) inner 'textBlocks' key => saved inner
     * block, within that outer block.
     *
     * @param array<string|int, mixed> $keyed       Any array with the relevant key order (values unused).
     * @param array                    $savedBlocks Saved nested elements, in the same order.
     * @return array<string|int, mixed> Key => saved element.
     */
    private function _zipMatrixKeysToSavedBlocks(array $keyed, array $savedBlocks): array
    {
        $keys = array_keys($keyed);
        $map  = [];

        foreach ($savedBlocks as $i => $savedBlock) {
            if (isset($keys[$i])) {
                $map[$keys[$i]] = $savedBlock;
            }
        }

        return $map;
    }

    /**
     * Soft-deletes every nested entry of $entryTypeHandle that $field
     * currently owns on $owner (ownerId + fieldId scoped) — the "delete
     * nested rows for (owner, field)" step shared by two callers:
     * {@see _writeNestedActionButtonsOnField()}'s delete-before-recreate (a
     * block whose identity survived this sync — preserveBlockIdentity) and
     * {@see _deleteStaleNestedActionButtons()}'s pre-save sweep (a block
     * this sync is about to replace outright — see that method's docblock
     * for why Craft never does this on its own for a CKEditor field).
     *
     * @param Entry          $owner           The element owning the nested entries (ownerId).
     * @param FieldInterface $field           The CKEditor field owning them (fieldId).
     * @param string         $entryTypeHandle Only entries of this entry type handle are deleted.
     * @return void
     */
    private function _deleteNestedActionButtonRows(Entry $owner, FieldInterface $field, string $entryTypeHandle): void
    {
        $existingNested = Entry::find()
            ->ownerId($owner->id)
            ->fieldId($field->id)
            ->status(null)
            ->all();

        foreach ($existingNested as $existingEntry) {
            if ($existingEntry->getType()->handle === $entryTypeHandle) {
                Craft::$app->getElements()->deleteElement($existingEntry);
            }
        }
    }

    /**
     * Sweeps away `actionButtons` nested entries CKEditor will otherwise
     * never delete on its own, for every Text block a whole-page-replace
     * re-sync is about to overwrite.
     *
     * craft\ckeditor\Field has NO beforeElementDelete()/afterElementDelete()
     * override (unlike craft\fields\Matrix::beforeElementDelete(), vendor/
     * craftcms/cms/src/fields/Matrix.php:1637-1647, which calls
     * entryManager()->deleteNestedElements() on the owner's soft-delete) —
     * so when a re-sync WITHOUT preserveBlockIdentity soft-deletes the OLD
     * Text block via the outer contentBlocks Matrix's own save, the
     * `actionButtons` entries that old block owned are never cleaned up.
     * They stay live, orphaned, and accumulate one extra set every re-sync.
     * {@see _writeNestedActionButtonsOnField()}'s own delete-before-recreate
     * step only ever protects a block whose identity survives
     * (preserveBlockIdentity) — it has no way to reach a block this sync is
     * about to replace outright, hence this separate, earlier sweep.
     *
     * MUST run BEFORE the owner's Matrix-replacing save — the old blocks
     * are only queryable up to that point. Called from importPage()'s
     * existing-entry branch and _importCollectionChild()'s existing-entry
     * branch, both immediately before setFieldValues()/saveElement(). Never
     * called on the create path — a brand-new entry has no prior blocks to
     * sweep.
     *
     * Walks $existing's CURRENT top-level blocks (read fresh from the DB,
     * NOT this run's built matrixData — the point is to catch every row
     * before this save makes it unreachable). For every block whose entry
     * type matches the Text block's outer type — plus each of its own
     * current `textBlocks` inner entries — resolves the richText CKEditor
     * field on that element's layout and deletes any nested entries of the
     * configured type it owns, via the same {@see _deleteNestedActionButtonRows()}
     * helper {@see _writeNestedActionButtonsOnField()} uses. Wrapped in a
     * try/catch per top-level block — a failure warns and moves on, it
     * never aborts the page or blocks the save that follows.
     *
     * A no-op when textBlockNestedButtons is disabled — nothing to sweep.
     *
     * @param Entry  $existing     The entry about to be re-saved (its CURRENT blocks are read).
     * @param string $matrixHandle The contentBlocks Matrix field handle the entry actually
     *                             carries its blocks under (importPage()'s config['matrixField'],
     *                             or a collection child's routed 'blocksField').
     * @param array  $config       Resolved run config — re-passed into MatrixBuilder::prepare()
     *                             defensively so the 'text' mapping is resolvable regardless of
     *                             call order (prepare() is deterministic and cheap to re-run;
     *                             every caller already calls it earlier in the same run).
     * @param array  &$result      Page result — warnings appended on failure.
     * @return void
     */
    private function _deleteStaleNestedActionButtons(Entry $existing, string $matrixHandle, array $config, array &$result): void
    {
        $nestedConfig = ContentIQImporter::$plugin->matrixBuilder->getTextBlockNestedButtonsConfig();

        if (empty($nestedConfig['enabled'])) {
            return;
        }

        ContentIQImporter::$plugin->matrixBuilder->prepare($config);

        $textOuterType = ContentIQImporter::$plugin->matrixBuilder->getTextBlockOuterType();

        if ($textOuterType === null) {
            return;
        }

        $entryTypeHandle = (string)($nestedConfig['entryType'] ?? 'actionButtons');

        try {
            $blocks = $existing->getFieldValue($matrixHandle)->status(null)->all();
        } catch (Throwable $e) {
            Craft::warning("ContentIQImporter: could not load existing blocks to sweep stale action-button entries on owner {$existing->id}: " . $e->getMessage(), __METHOD__);
            $result['warnings'][] = 'Could not sweep stale action-button entries before this sync\'s write — some may be left orphaned.';

            return;
        }

        foreach ($blocks as $block) {
            if ($block->getType()->handle !== $textOuterType) {
                continue;
            }

            try {
                $richTextField = $block->getFieldLayout()?->getFieldByHandle('richText');

                if (class_exists('craft\\ckeditor\\Field') && $richTextField instanceof \craft\ckeditor\Field) {
                    $this->_deleteNestedActionButtonRows($block, $richTextField, $entryTypeHandle);
                }

                $innerBlocks = $block->getFieldValue('textBlocks')?->status(null)->all() ?? [];

                foreach ($innerBlocks as $innerBlock) {
                    $innerField = $innerBlock->getFieldLayout()?->getFieldByHandle('richText');

                    if (class_exists('craft\\ckeditor\\Field') && $innerField instanceof \craft\ckeditor\Field) {
                        $this->_deleteNestedActionButtonRows($innerBlock, $innerField, $entryTypeHandle);
                    }
                }
            } catch (Throwable $e) {
                Craft::warning("ContentIQImporter: failed to sweep stale action-button entries for block {$block->id}: " . $e->getMessage(), __METHOD__);
                $result['warnings'][] = "Could not sweep stale action-button entries for a Text block being replaced — some may be left orphaned: {$e->getMessage()}";
            }
        }
    }

    /**
     * Creates the CKEditor nested `actionButtons` entries MatrixBuilder
     * queued for a Text block's CTA buttons (textBlockNestedButtons config —
     * see MatrixBuilder::getTextBlockNestedButtonsConfig() and
     * docs/block-mapping.md "Text blocks — nested action buttons"), and
     * splices the resulting `<craft-entry data-entry-id="…">` tags back into
     * the block's richText HTML.
     *
     * MUST run after $owner has a real saved id — a CKEditor nested entry
     * has no "new1"-style placeholder; its id must be genuine before it can
     * even appear as a `<craft-entry>` reference (CKEditor's HTML purifier
     * strips any other marker on save — see NodesRenderer class docblock).
     * That forces a two-phase save for every affected block: MatrixBuilder
     * already wrote it with prose-only richText (button runs stripped) when
     * the owner first saved; this method creates the nested entries against
     * the now-real block id, then re-saves the block with the button runs
     * spliced back in as `<craft-entry>` tags.
     *
     * A no-op when $pending is empty (the common case — most pages have no
     * Text block CTA buttons at all, or the feature is disabled). Every
     * top-level block is processed in its own try/catch, and every
     * individual nested-entry creation inside that in its own — a failure
     * anywhere falls back to today's inline <a> HTML for just the affected
     * button run (via NodesRenderer::renderButtonsAsHtml()) and adds a page
     * warning; it can never fail the page or lose the other blocks/rows.
     *
     * Idempotency: this deletes any existing nested entries already owned by
     * (block id, richText field id) of the configured entry type before
     * creating this run's — required because a block's element id can
     * survive across syncs (preserveBlockIdentity — see docs/block-mapping.md)
     * or because a project might re-run this method more than once against
     * the same block; without the delete, re-syncing would pile up duplicate
     * nested entries every run instead of replacing them (the same
     * whole-page-replace model this plugin uses everywhere else).
     *
     * CORRECTION — without preserveBlockIdentity, Craft does NOT reconcile
     * the OLD block's nested `actionButtons` entries on its own.
     * craft\ckeditor\Field has no beforeElementDelete()/afterElementDelete()
     * override (unlike craft\fields\Matrix::beforeElementDelete(), vendor/
     * craftcms/cms/src/fields/Matrix.php:1637-1647, which calls
     * entryManager()->deleteNestedElements() when the OWNER Matrix block
     * itself is soft-deleted) — so when the outer contentBlocks Matrix
     * replaces a Text block with a new one this sync, the OLD block's
     * `actionButtons` entries are left live and orphaned, growing by one set
     * every re-sync. That is exactly what {@see _deleteStaleNestedActionButtons()}
     * exists to sweep, BEFORE the replacing save — see its own docblock; this
     * method's own delete-before-recreate above only ever protects a block
     * whose identity survives (preserveBlockIdentity), which is the
     * complementary, narrower case.
     *
     * @param Entry  $owner               The just-saved owner entry (existing or newly created).
     * @param array<string|int, array{richText?: array, textBlocks?: array<string, array>}> $pending
     *                                    MatrixBuilder::build()'s pendingNestedButtons — emitted top-level
     *                                    Matrix key => segment lists (see its docblock).
     * @param array<string|int, string[]> $blockKeyConsumption Emitted key => payload block id(s), from
     *                                    MatrixBuilder::build() — only its KEY ORDER is used here, to zip
     *                                    against the owner's saved top-level blocks (see
     *                                    _zipMatrixKeysToSavedBlocks()).
     * @param string $matrixHandle        The contentBlocks Matrix field handle the owner actually saved
     *                                    its blocks under (importPage()'s config['matrixField'], or a
     *                                    collection child's routed 'blocksField' — see _importCollectionChild()).
     * @param array  &$result             Page result — warnings and the nestedButtonRows counter appended.
     * @return void
     */
    private function _writeNestedActionButtons(Entry $owner, array $pending, array $blockKeyConsumption, string $matrixHandle, array &$result): void
    {
        if (empty($pending) || !$owner->id) {
            return;
        }

        $nestedConfig = ContentIQImporter::$plugin->matrixBuilder->getTextBlockNestedButtonsConfig();

        if (empty($nestedConfig['enabled'])) {
            // Shouldn't happen ($pending is only ever populated when the
            // config was enabled at build() time), but the config could in
            // principle be flipped mid-run in a future refactor — never
            // write against a disabled feature.
            return;
        }

        try {
            $savedBlocks = $owner->getFieldValue($matrixHandle)->status(null)->all();
        } catch (Throwable $e) {
            Craft::warning("ContentIQImporter: could not load saved blocks for nested action buttons on owner {$owner->id}: " . $e->getMessage(), __METHOD__);
            $result['warnings'][] = 'Could not create nested action-button entries — the saved blocks could not be re-read.';

            return;
        }

        $keyToBlock = $this->_zipMatrixKeysToSavedBlocks($blockKeyConsumption, $savedBlocks);

        foreach ($pending as $key => $columns) {
            try {
                $block = $keyToBlock[$key] ?? null;

                if ($block === null) {
                    $result['warnings'][] = "Could not locate the saved Text block for its action buttons (key '{$key}') — buttons left as a link instead of a managed entry.";
                    continue;
                }

                if (isset($columns['richText'])) {
                    $this->_writeNestedActionButtonsOnField($block, 'richText', $columns['richText'], $nestedConfig, $result);
                }

                if (!empty($columns['textBlocks'])) {
                    $innerSaved      = $block->getFieldValue('textBlocks')->status(null)->all();
                    $innerKeyToBlock = $this->_zipMatrixKeysToSavedBlocks($columns['textBlocks'], $innerSaved);

                    foreach ($columns['textBlocks'] as $innerKey => $segments) {
                        $innerBlock = $innerKeyToBlock[$innerKey] ?? null;

                        if ($innerBlock === null) {
                            $result['warnings'][] = "Could not locate the saved inner text column for its action buttons (key '{$innerKey}') — buttons left as a link instead of a managed entry.";
                            continue;
                        }

                        $this->_writeNestedActionButtonsOnField($innerBlock, 'richText', $segments, $nestedConfig, $result);
                    }
                }
            } catch (Throwable $e) {
                Craft::warning("ContentIQImporter: nested action-button write failed for Text block key '{$key}': " . $e->getMessage(), __METHOD__);
                $result['warnings'][] = "Could not create nested action-button entries for a Text block — buttons left as-is: {$e->getMessage()}";
            }
        }
    }

    /**
     * Rewrites ONE richText field's action-button segments — the per-field
     * worker behind {@see _writeNestedActionButtons()}, called once for a
     * Text block's own outer richText and once per second-column inner
     * textBlock.
     *
     * Verifies $fieldHandle is a genuine `craft\ckeditor\Field` that allows
     * the configured nested entry type (via `class_exists()` — craftcms/
     * ckeditor is assumed installed on the target site, same as verbb/hyper
     * and nystudio107/craft-seomatic, never a composer dependency of this
     * plugin — see AGENTS.md). Either check failing falls back to today's
     * inline <a> HTML for every button segment (NodesRenderer::renderButtonsAsHtml())
     * and warns once, rather than silently dropping the buttons.
     *
     * @param Entry  $target       The saved entry carrying the richText field (a top-level Text
     *                             block or one of its inner textBlock entries).
     * @param string $fieldHandle  The richText field's handle (always 'richText' — see
     *                             defaults.php's 'text' mapping).
     * @param array  $segments     The full ordered segment list for this field (from
     *                             NodesRenderer::renderSegmented() — see MatrixBuilder's
     *                             text_columns branch).
     * @param array  $nestedConfig The resolved textBlockNestedButtons config
     *                             (MatrixBuilder::getTextBlockNestedButtonsConfig()).
     * @param array  &$result      Page result — warnings and the nestedButtonRows counter appended.
     * @return void
     */
    private function _writeNestedActionButtonsOnField(Entry $target, string $fieldHandle, array $segments, array $nestedConfig, array &$result): void
    {
        $entryTypeHandle   = (string)($nestedConfig['entryType'] ?? 'actionButtons');
        $matrixFieldHandle = (string)($nestedConfig['matrixField'] ?? 'actionButtons');

        $field = $target->getFieldLayout()?->getFieldByHandle($fieldHandle);
        $isCkeditorField = class_exists('craft\\ckeditor\\Field') && $field instanceof \craft\ckeditor\Field;

        $matchedType = null;
        if ($isCkeditorField) {
            foreach ($field->getEntryTypes() as $candidate) {
                if ($candidate->handle === $entryTypeHandle) {
                    $matchedType = $candidate;
                    break;
                }
            }
        }

        if (!$isCkeditorField || $matchedType === null) {
            $html = $this->_renderSegmentsAsHtml($segments);
            $target->setFieldValue($fieldHandle, $html);

            if (!Craft::$app->getElements()->saveElement($target, false)) {
                $result['warnings'][] = "Could not save a Text block's '{$fieldHandle}' field while falling back to link-rendered action buttons.";

                return;
            }

            $result['warnings'][] = $isCkeditorField
                ? "A Text block's '{$fieldHandle}' field doesn't allow the '{$entryTypeHandle}' entry type — its action buttons were rendered as links instead of managed entries."
                : "A Text block's '{$fieldHandle}' field isn't a CKEditor field — its action buttons were rendered as links instead of managed entries.";

            return;
        }

        // Idempotency — see _writeNestedActionButtons()'s docblock: delete
        // this field's existing nested entries of the configured type before
        // recreating them, so re-syncing a block whose identity survived
        // (preserveBlockIdentity) never piles up duplicates.
        $this->_deleteNestedActionButtonRows($target, $field, $entryTypeHandle);

        $html      = '';
        $sortOrder = 0;

        foreach ($segments as $segment) {
            if (isset($segment['html'])) {
                $html .= $segment['html'];
                continue;
            }

            if (!isset($segment['buttons'])) {
                continue;
            }

            $sortOrder++;
            $nested      = new Entry();
            $saved       = false;
            $failMessage = null;

            try {
                $nested->fieldId = $field->id;
                $nested->typeId  = $matchedType->id;
                $nested->siteId  = $target->siteId;
                $nested->setPrimaryOwner($target);
                $nested->setOwner($target);
                $nested->setSortOrder($sortOrder);
                $nested->setSaveOwnership(true);
                $nested->setFieldValue(
                    $matrixFieldHandle,
                    ContentIQImporter::$plugin->matrixBuilder->buildActionButtonsMatrixFromSegment($segment['buttons']),
                );

                $saved = Craft::$app->getElements()->saveElement($nested, false);

                if (!$saved) {
                    $failMessage = implode(', ', $nested->getFirstErrors());
                }
            } catch (Throwable $e) {
                $saved       = false;
                $failMessage = $e->getMessage();
            }

            if (!$saved) {
                $result['warnings'][] = "Could not create a nested action-button entry: {$failMessage} — rendered as a link instead.";
                $html .= ContentIQImporter::$plugin->nodes->renderButtonsAsHtml($segment['buttons']);
                continue;
            }

            $html .= '<craft-entry data-entry-id="' . $nested->id . '">&nbsp;</craft-entry>';
            $result['nestedButtonRows'] = ($result['nestedButtonRows'] ?? 0) + 1;
        }

        $target->setFieldValue($fieldHandle, $html);

        if (!Craft::$app->getElements()->saveElement($target, false)) {
            $result['warnings'][] = "Could not save a Text block's '{$fieldHandle}' field after writing its nested action-button entries.";
        }
    }

    /**
     * Renders a full renderSegmented() segment list back to plain HTML —
     * html segments verbatim, button segments via
     * NodesRenderer::renderButtonsAsHtml() — used by
     * {@see _writeNestedActionButtonsOnField()}'s whole-field fallback when
     * the richText field can't take a nested `actionButtons` entry at all.
     *
     * @param array $segments Ordered segment list from NodesRenderer::renderSegmented().
     * @return string
     */
    private function _renderSegmentsAsHtml(array $segments): string
    {
        $html = '';

        foreach ($segments as $segment) {
            if (isset($segment['html'])) {
                $html .= $segment['html'];
            } elseif (isset($segment['buttons'])) {
                $html .= ContentIQImporter::$plugin->nodes->renderButtonsAsHtml($segment['buttons']);
            }
        }

        return $html;
    }

    /**
     * Creates (or updates) a per-page callToActionEntry from a ContentIQ CTA
     * block. Only invoked for `fields.source === 'page'` blocks — the router,
     * _resolveCtaBlocks(), sends `'global'`-source blocks to
     * _resolveGlobalCtaEntry() instead (see docs/block-mapping.md#cta-entry-creation).
     *
     * Extracts title from the first heading node, renders richText from non-button
     * nodes, imports image if present, and builds actionButtons Matrix entries from
     * ctaButton nodes in the nodes array (or falls back to a flat fields.buttons array).
     *
     * Identity resolution (contentiq_cta_syncs, keyed on page id + block id):
     *   - $pageId (document.id) and the block's own `id` (stable within a page,
     *     survives edits/reorders) are both required to have a "stable identity".
     *     Either missing (older export without a page id, or a block with no id)
     *     falls back entirely to the pre-existing title-only behaviour below —
     *     no map row is read or written.
     *   - With a stable identity: look up contentiq_cta_syncs by (page_id,
     *     block_id). A live mapped element wins outright (update, done) —
     *     UNLESS that mapped element id is the shared global CTA entry (see
     *     _getGlobalCtaEntryId()), in which case the mapping is treated as
     *     poisoned (a page can never legitimately map onto the global entry
     *     — see the rule below) and is ignored, falling through to the
     *     title lookup as if unmapped.
     *   - No mapping row (or a stale/poisoned one): fall back to the legacy
     *     `->title($title)` lookup, excluding the global CTA entry id from
     *     the candidates. A match is adopted — updated and recorded into
     *     contentiq_cta_syncs — so the *next* sync resolves it by id instead
     *     of title. No match creates a new entry and records it.
     *   - $claimedElementIds (by reference, one array per importPage() call)
     *     tracks every element a stable-identity block has already
     *     created/adopted/mapped this run, so a second block sharing the same
     *     (or blank) title doesn't also adopt the first block's entry — the
     *     bug this whole mechanism replaces.
     *
     * Blocks without a stable identity keep the original behaviour byte for
     * byte: same title collisions as before, no map reads/writes. This is
     * intentional back-compat for payloads exported before the block carried
     * a stable id.
     *
     * RULE: this page-scoped path never writes the shared global CTA entry.
     * `Entry::find()->title($title)` parses a leading operator/comma/`*` in
     * the value (see `craft\helpers\Db::escapeParam()`), so an unescaped
     * ContentiQ title could otherwise match — and silently adopt — an
     * unrelated entry, including the global one created by the first
     * `'global'` block of the run (see _resolveGlobalCtaEntry()). Every
     * title/slug/filename value from ContentiQ is escaped for this reason;
     * on top of that, both the stable-identity map lookup and the
     * title-fallback query here explicitly exclude the global CTA entry id,
     * so a page can never end up "owning" the site-wide entry even if a
     * stale mapping row points at it.
     *
     * @param array    $ctaBlock          The raw CTA block from the JSON (its `id` is
     *                                    the stable block id when present).
     * @param array    &$result           Result array, mutated to add warnings/images.
     * @param bool     $dryRun
     * @param int|null $pageId            ContentIQ document.id for the page being imported.
     * @param array    &$claimedElementIds Element ids already claimed this run by a
     *                                    stable-identity CTA block (title-collision guard).
     * @return int|null The CTA entry ID, or null on failure.
     */
    private function _resolveCtaEntry(array $ctaBlock, array &$result, bool $dryRun, ?int $pageId, array &$claimedElementIds): ?int
    {
        // A linked block never goes through the per-page identity below: it
        // resolves the shared entry (dry run and real run alike).
        if (SharedCta::sharedId($ctaBlock) !== null) {
            return $this->_resolveSharedHostBlock($ctaBlock, $result, $dryRun)['entryId'];
        }

        $title = $this->_extractCtaTitle($ctaBlock);

        // The block's own stable id (e.g. "Call to Action-0") — unique within a
        // page, survives edits/reorders. Absent/empty on older exports.
        $blockId = isset($ctaBlock['id']) && $ctaBlock['id'] !== '' ? (string)$ctaBlock['id'] : null;
        $hasStableIdentity = $pageId !== null && $pageId > 0 && $blockId !== null;

        // Entries a per-page CTA must never adopt: the global CTA entry and
        // every shared Call to Action entry (amendment 7).
        $protectedIds = $this->_protectedCtaEntryIds();
        $globalCtaId  = $this->_getGlobalCtaEntryId();

        if ($dryRun) {
            // Idempotency check for dry run — prefer the stable (page_id, block_id)
            // map when available, else fall back to the title lookup.
            if ($hasStableIdentity) {
                $mappedElementId = (new Query())
                    ->select(['element_id'])
                    ->from('{{%contentiq_cta_syncs}}')
                    ->where(['page_id' => $pageId, 'block_id' => $blockId])
                    ->scalar();

                // Query::scalar() returns false when no row matches. A mapping
                // onto the global CTA entry is poisoned (see docblock) —
                // ignore it and fall through to the title lookup below as if
                // unmapped.
                if ($mappedElementId !== false && !in_array((int)$mappedElementId, $protectedIds, true)) {
                    $mapped = Entry::find()->id((int)$mappedElementId)->status(null)->one();
                    if ($mapped !== null) {
                        return $mapped->id;
                    }
                }
            }

            $titleQuery = Entry::find()->section('callsToAction')->title(Db::escapeParam($title))->status(null);

            if (!empty($protectedIds)) {
                $titleQuery->id(array_merge(['not'], $protectedIds));
            }

            return $titleQuery->one()?->id;
        }

        // Resolve section and entry type.
        $section = Craft::$app->entries->getSectionByHandle('callsToAction');
        if ($section === null) {
            $result['warnings'][] = "Section 'callsToAction' not found — CTA block skipped.";

            return null;
        }

        $entryType = Craft::$app->entries->getEntryTypeByHandle('callToActionEntry');
        if ($entryType === null) {
            $result['warnings'][] = "Entry type 'callToActionEntry' not found — CTA block skipped.";

            return null;
        }

        // Field values (richText/image/desktopBackgroundImage/actionButtons) —
        // shared with _resolveGlobalCtaEntry() so both CTA destinations map
        // ContentIQ's fields identically. See _buildCtaContentValues().
        $ctaFieldValues = $this->_buildCtaContentValues($ctaBlock, $dryRun, $result);

        // Idempotency — update an existing entry rather than creating a duplicate.
        //
        // 1. Stable identity present → look up contentiq_cta_syncs by
        //    (page_id, block_id). A live mapped element wins outright.
        $existing = null;

        if ($hasStableIdentity) {
            $mappedElementId = (new Query())
                ->select(['element_id'])
                ->from('{{%contentiq_cta_syncs}}')
                ->where(['page_id' => $pageId, 'block_id' => $blockId])
                ->scalar();

            // Query::scalar() returns false when no row matches. A mapping
            // onto the global CTA entry is poisoned (see docblock) — treat
            // it as unmapped so this page gets its own entry below and
            // _upsertCtaMap() remaps it, instead of silently overwriting the
            // shared global entry's content.
            if ($mappedElementId !== false) {
                if (!in_array((int)$mappedElementId, $protectedIds, true)) {
                    $existing = Entry::find()->id((int)$mappedElementId)->status(null)->one();
                } else {
                    $result['warnings'][] = 'CTA block was previously mapped onto the global or a shared Call to Action entry — created a separate page entry instead.';
                }
            }
        }

        // 2. No mapping row (or a stale/poisoned one) — fall back to the
        //    legacy title lookup, excluding the global CTA entry id (a page
        //    must never adopt it — see docblock) and any element another
        //    CTA block already claimed this run, so two same/blank-titled
        //    blocks don't both adopt the same entry.
        if ($existing === null) {
            $titleQuery = Entry::find()->section('callsToAction')->title(Db::escapeParam($title))->status(null);

            if (!empty($protectedIds)) {
                $titleQuery->id(array_merge(['not'], $protectedIds));
            }

            $existing = $titleQuery->one();

            if ($hasStableIdentity && $existing !== null && in_array($existing->id, $claimedElementIds, true)) {
                $existing = null;
            }
        }

        if ($existing !== null) {
            $existing->setFieldValues($ctaFieldValues);

            if (!Craft::$app->getElements()->saveElement($existing, false)) {
                $errors = implode(', ', $existing->getFirstErrors());
                Craft::warning("ContentIQImporter: CTA entry update failed for '{$title}': {$errors}", __METHOD__);
            }

            if ($hasStableIdentity) {
                // Adopts a title-matched entry into the map on first sync, or
                // simply refreshes dateUpdated when already mapped.
                $this->_upsertCtaMap($pageId, $blockId, $existing->id);
                $claimedElementIds[] = $existing->id;
            }

            return $existing->id;
        }

        // Create the CTA entry.
        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId    = $entryType->id;
        $entry->siteId    = Craft::$app->getSites()->getPrimarySite()->id;
        $entry->title     = $title;

        $entry->setFieldValues($ctaFieldValues);

        $saved = Craft::$app->getElements()->saveElement($entry, false);

        if (!$saved) {
            $errors = implode(', ', $entry->getFirstErrors());
            $result['warnings'][] = "Failed to create CTA entry '{$title}': {$errors}";
            Craft::warning("ContentIQImporter: CTA entry save failed: {$errors}", __METHOD__);

            return null;
        }

        if ($hasStableIdentity) {
            $this->_upsertCtaMap($pageId, $blockId, $entry->id);
            $claimedElementIds[] = $entry->id;
        }

        return $entry->id;
    }

    // Testimonials page entries (export schema 1.10.0)
    // =========================================================================

    /**
     * Imports a Testimonials PAGE (`document.content_type: "testimonials"`):
     * one entry in the `testimonials` section, keyed by `document.id` through
     * `contentiq_entry_syncs.contentiq_page_id` (no table of its own).
     *
     * Dispatched from importPage() ahead of getContentTypeRoute()/Mappings —
     * the fixed route wins over any `testimonials` Mappings row, and
     * _importCollectionChild() is never reached. The entry is `fields` only
     * (quote, customer_name, optional rating): no blocks, body, SEO, assets,
     * URL, structure position or redirect (legacyUrl is forced null). It locks
     * after its first sync like any page — ImportPagesJob's lock check resolves
     * it through findExistingEntry().
     *
     * Adoption: an entry the old generic collection import wrote for the same
     * page id is updated in place. If that entry sits in a section other than
     * `testimonials` it is skipped with a warning (no write, no create, no
     * move). Status is left as _importCollectionChild() leaves it (a new entry
     * takes the section default; an existing one is untouched); there is no
     * ordering (a channel, newest first).
     *
     * @param array $data   Decoded single-page export.
     * @param array $config Merged plugin config (postDate toggle).
     * @param bool  $dryRun If true, resolve and report without writing.
     * @param array $result Result skeleton from importPage().
     * @return array
     */
    private function _importTestimonialPage(array $data, array $config, bool $dryRun, array $result): array
    {
        $result['contentType']  = Testimonials::CONTENT_TYPE;
        $result['sectionLabel'] = 'Testimonials';
        $result['legacyUrl']    = null;
        $result['blockNotes']   = '';

        ContentIQImporter::$plugin->nodes->setAssetKeys([]);

        if (!Testimonials::isComplete($data)) {
            // ContentIQ never emits one; a hand-built payload must not create an empty entry.
            $result['skipped']    = true;
            $result['success']    = true;
            $result['warnings'][] = 'Testimonial has no Quote or no title — skipped.';

            return $result;
        }

        $existing = $this->_lookupTestimonialEntry($data);

        if ($existing !== null && $existing['section'] !== Testimonials::SECTION_HANDLE) {
            // entryId stays null so the ack and auto-lock steps never touch it.
            $result['entryFound'] = true;
            $result['skipped']    = true;
            $result['success']    = true;
            $result['warnings'][] = "This testimonial's existing entry is in the '{$existing['section']}' section, not '" . Testimonials::SECTION_HANDLE . "' — skipped. Move it to the Testimonials section (or delete it) and sync again.";

            return $result;
        }

        $result['entryFound'] = $existing !== null;
        $result['entryId']    = $existing['id'] ?? null;

        if ($dryRun) {
            $result['success'] = true;

            return $result;
        }

        $title  = trim((string)$data['document']['title']);
        $slug   = trim((string)($data['document']['slug'] ?? ''));
        $values = Testimonials::fieldValues($data['fields'] ?? [], $existing === null);

        $entryId = $this->_saveTestimonialEntry(
            $existing['id'] ?? null,
            $data,
            (bool)($config['postDate']['collections'] ?? true),
            $title,
            $slug,
            $values,
            $result,
        );

        if ($entryId === null) {
            return $this->_fatal($result, "Failed to save testimonial entry '{$title}'.");
        }

        $result['entryId'] = $entryId;
        $result['success'] = true;

        return $result;
    }

    /**
     * Craft seam: the entry a testimonial page maps to (shared resolver, so
     * the lock check and the write agree) as {id, section handle}, or null.
     *
     * @param array $data Decoded single-page export.
     * @return array{id: int, section: string}|null
     */
    protected function _lookupTestimonialEntry(array $data): ?array
    {
        $entry = $this->findExistingEntry($data);

        if ($entry === null) {
            return null;
        }

        return ['id' => (int)$entry->id, 'section' => (string)($entry->getSection()->handle ?? '')];
    }

    /**
     * Craft seam: creates or updates the testimonial entry.
     *
     * @param int|null $existingId Entry to update, or null to create.
     * @param array    $data       Decoded single-page export (post date).
     * @param bool     $postDate   The resolved postDate.collections toggle.
     * @param string   $title
     * @param string   $slug
     * @param array    $fieldValues
     * @param array    &$result
     * @return int|null The entry id, or null on failure (warning recorded).
     */
    protected function _saveTestimonialEntry(?int $existingId, array $data, bool $postDate, string $title, string $slug, array $fieldValues, array &$result): ?int
    {
        $section   = Craft::$app->entries->getSectionByHandle(Testimonials::SECTION_HANDLE);
        $entryType = Craft::$app->entries->getEntryTypeByHandle(Testimonials::ENTRY_TYPE_HANDLE);

        if ($section === null || $entryType === null) {
            $result['warnings'][] = "Section '" . Testimonials::SECTION_HANDLE . "' or entry type '" . Testimonials::ENTRY_TYPE_HANDLE . "' not found in Craft — testimonial skipped.";

            return null;
        }

        $entry = $existingId !== null ? Entry::find()->id($existingId)->status(null)->one() : null;

        if ($entry === null) {
            $entry            = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId    = $entryType->id;
            $entry->siteId    = Craft::$app->getSites()->getPrimarySite()->id;

            if ($slug !== '') {
                $entry->slug = $slug;
            }
        }

        $entry->title = $title;
        $this->_applyPostDate($entry, $data, $postDate, $result);
        $entry->setFieldValues($this->_filterToValidFields($fieldValues, $entry->getFieldLayout(), $result));

        if (!Craft::$app->getElements()->saveElement($entry, false)) {
            $errors = implode(', ', $entry->getFirstErrors());
            $result['warnings'][] = "Failed to save testimonial '{$title}': {$errors}";
            Craft::warning("ContentIQImporter: testimonial save failed: {$errors}", __METHOD__);

            return null;
        }

        $this->_refreshUri($entry, $result);

        return (int)$entry->id;
    }

    // Shared Call to Action entries (export schema 1.9.0)
    // =========================================================================

    /**
     * Imports a Call to Action PAGE (`document.content_type: "calls_to_action"`):
     * upserts ONE `callsToAction` entry keyed by `shared_id` in
     * `contentiq_shared_cta_syncs`. This is the only writer that updates a
     * shared entry (a host block is create-if-missing only).
     *
     * Dispatched from importPage() ahead of getContentTypeRoute()/Mappings and
     * never offered under Mappings. There is no URL, SEO, structure position or
     * redirect: legacyUrl is forced null (PASS 4 skips it) and the job skips
     * structure positioning because content_type is set. The entry locks like
     * a page: ImportPagesJob's lock check resolves it through
     * findExistingEntry(), and the auto-lock step records its sync row.
     *
     * The title follows the ContentIQ page title. Whole-page replace: image,
     * background image and buttons are cleared when absent from the payload.
     * An image that IS in the payload but didn't arrive leaves the entry's as
     * it was.
     *
     * Syncing one never moves a file Craft already has, locked or not: the host
     * page files a carried image in its own folder, and the two would pass it
     * back and forth. A file Craft doesn't have is downloaded into the base
     * asset folder (on a locked page, into its ContentiQ folder inside it).
     *
     * @param array $data   Decoded single-page export.
     * @param array $config Merged contentiq config.
     * @param bool  $dryRun If true, resolve and report without writing.
     * @param array $result Result skeleton from importPage().
     * @return array
     */
    private function _importSharedCtaPage(array $data, array $config, bool $dryRun, array $result): array
    {
        $result['contentType']  = SharedCta::CONTENT_TYPE;
        $result['sectionLabel'] = 'Calls to Action';
        $result['legacyUrl']    = null;
        $result['blockNotes']   = '';

        ContentIQImporter::$plugin->nodes->setAssetKeys([]);

        $block = null;

        foreach ($data['blocks'] ?? [] as $candidate) {
            if (($candidate['type'] ?? '') === 'call_to_action') {
                $block = $candidate;
                break;
            }
        }

        $sharedId = SharedCta::sharedIdForPage($data);

        if ($block === null || $sharedId === null) {
            $result['skipped']    = true;
            $result['success']    = true;
            $result['warnings'][] = 'Call to Action page has no call_to_action block — skipped.';

            return $result;
        }

        $title = trim((string)($data['document']['title'] ?? ''));

        if ($title === '') {
            $title = $this->_extractCtaTitle($block);
        }

        $existingId           = $this->_sharedEntryId($sharedId);
        $result['entryFound'] = $existingId !== null;
        $result['entryId']    = $existingId;

        // This page's own image target, never whatever the page before left.
        $prepared = true;

        try {
            $this->_preparePageAssetTargets($data, $config, $dryRun, mayMove: false);
        } catch (Throwable $e) {
            // Without an image in the payload the page doesn't need a target.
            if (is_array($block['fields']['image'] ?? null) || is_array($block['fields']['background_image'] ?? null)) {
                throw $e;
            }

            // A failed prepare() leaves the page before's state in place.
            ContentIQImporter::$plugin->images->reset();
            $prepared = false;
            Craft::warning('ContentIQImporter: no image target for a Call to Action page without an image: ' . $e->getMessage(), __METHOD__);
        }

        $values = $this->_buildCtaContentValues($block, $dryRun, $result);

        // Whole-page replace: an absent image/button clears what is there.
        foreach (['image' => 'image', 'desktopBackgroundImage' => 'background_image'] as $handle => $key) {
            $image = $block['fields'][$key] ?? null;

            if (!is_array($image)) {
                $values[$handle] ??= [];
            } elseif (empty($image['url']) && !$dryRun) {
                $result['warnings'][] = MatrixBuilder::imageFailedWarning($image + ['url' => '']);
            }
        }

        $values['actionButtons'] ??= [];

        // What a locked page's gallery kept out, as on any other page.
        if ($prepared) {
            $result['galleryWarnings'] = ContentIQImporter::$plugin->images->moveReplacedFromProtectedFolders($dryRun);
            $result['warnings']        = array_merge($result['warnings'], $result['galleryWarnings']);
        }

        if ($dryRun) {
            // Remember what the real run would create, so a link-only host
            // later in this run relates to it instead of being left out.
            if ($existingId === null) {
                $this->_dryRunSharedCreated[$sharedId] = true;
            }

            $result['success'] = true;

            return $result;
        }

        $entryId = $this->_saveSharedCtaEntry($sharedId, $existingId, $title, $values, false, $result);

        if ($entryId === null) {
            return $this->_fatal($result, "Failed to save Call to Action entry '{$title}'.");
        }

        $this->_sharedCtaMemo[$sharedId] = $entryId;
        $result['entryId']               = $entryId;
        $result['success']               = true;

        return $result;
    }

    /**
     * Resolves a host block linked to a shared Call to Action (`fields.shared_id`).
     *
     * Create-if-missing ONLY, never an update (one writer: the CTA page). The
     * same code serves the dry run (`$dryRun` only gates the write), so a dry
     * run and a real run resolve to the same entry by construction.
     *
     *   - entry exists          → relate it (carried content ignored).
     *   - missing + carries     → create it from the carried content (once per
     *                             run, memoised) and relate it.
     *   - missing + link-only   → warn, return null: the caller omits the block
     *                             and no empty entry is ever created (G7).
     *
     * @param array $ctaBlock A raw call_to_action block carrying a shared_id.
     * @param array &$result  Result array — warnings/images appended.
     * @param bool  $dryRun
     * @return array{entryId: int|null, action: string} action: relate|create|omit.
     */
    private function _resolveSharedHostBlock(array $ctaBlock, array &$result, bool $dryRun): array
    {
        $sharedId   = (string)SharedCta::sharedId($ctaBlock);
        $existingId = $this->_sharedEntryId($sharedId);
        // A dry run remembers what it WOULD have created, so a second host in
        // the same run relates to it like it would for real.
        $exists     = $existingId !== null || ($dryRun && isset($this->_dryRunSharedCreated[$sharedId]));
        $action     = SharedCta::hostAction($ctaBlock, $exists);

        if ($action === 'relate') {
            $result['sharedCtaDecisions'][] = ['shared_id' => $sharedId, 'action' => 'relate'];

            return ['entryId' => $existingId, 'action' => 'relate'];
        }

        if ($action === 'omit') {
            $result['warnings'][]           = "Call to Action '{$sharedId}' is linked but has not been imported yet and this block carries no content — the block was left out. Sync the Calls to Action page first.";
            $result['sharedCtaDecisions'][] = ['shared_id' => $sharedId, 'action' => 'omit'];

            return ['entryId' => null, 'action' => 'omit'];
        }

        if ($dryRun) {
            $this->_dryRunSharedCreated[$sharedId] = true;
            $result['sharedCtaDecisions'][]        = ['shared_id' => $sharedId, 'action' => 'create'];

            return ['entryId' => null, 'action' => 'create'];
        }

        $values  = $this->_buildCtaContentValues($ctaBlock, false, $result);
        $entryId = $this->_saveSharedCtaEntry($sharedId, null, $this->_extractCtaTitle($ctaBlock), $values, true, $result);

        if ($entryId === null) {
            $result['sharedCtaDecisions'][] = ['shared_id' => $sharedId, 'action' => 'omit'];

            return ['entryId' => null, 'action' => 'omit'];
        }

        $this->_sharedCtaMemo[$sharedId] = $entryId;
        $result['sharedCtaDecisions'][]  = ['shared_id' => $sharedId, 'action' => 'create'];

        return ['entryId' => $entryId, 'action' => 'create'];
    }

    /**
     * Resolves a `source: "global"` host block linked to a shared entry: the
     * site-wide slot (globalContent.globalChooseCallToAction) relates to it and
     * the variable value/source go on the global fields (G1, answer 31).
     *
     * FIRST WINS, like the unshared global CTA: once a global block has
     * resolved this run ($_globalCtaResolvedThisRun, persisted across batches)
     * a later one — even with a different shared_id — is discarded silently.
     *
     * @param array $ctaBlock A raw call_to_action block (source global, shared_id set).
     * @param array &$result
     * @param bool  $dryRun   Same decisions, no writes (the slot claim is tracked
     *                        in $_dryRunGlobalClaimed, never the real flag).
     * @return bool True when this block resolved or the run was already claimed
     *              (the page still drops its inline block and flips the footer
     *              switch); false when nothing could be resolved (dangling link).
     */
    private function _resolveSharedGlobalCta(array $ctaBlock, array &$result, bool $dryRun = false): bool
    {
        // Carried content is create-if-missing for THIS block's own entry even
        // when the slot is already claimed (fixture: two global hosts).
        $resolved = $this->_resolveSharedHostBlock($ctaBlock, $result, $dryRun);
        $claimed  = $dryRun ? $this->_dryRunGlobalClaimed : $this->_globalCtaResolvedThisRun;
        $sharedId = (string)SharedCta::sharedId($ctaBlock);

        if ($claimed) {
            $result['sharedCtaDecisions'][] = ['shared_id' => $sharedId, 'action' => 'discard'];

            return true;
        }

        if ($resolved['action'] === 'omit') {
            return false;
        }

        if ($dryRun) {
            $this->_dryRunGlobalClaimed = true;
            $locked = $this->_globalSlotLocked();

            if ($locked) {
                $result['warnings'][] = self::GLOBAL_SLOT_LOCKED_WARNING;
            }

            $result['sharedCtaDecisions'][] = ['shared_id' => $sharedId, 'action' => $locked ? 'slot-locked' : 'slot'];

            return true;
        }

        if ($resolved['entryId'] === null) {
            return false;
        }

        $outcome = $this->_relateGlobalSlotToSharedEntry($resolved['entryId'], SharedCta::variable($ctaBlock), $result);

        // A save failure doesn't claim the run — the next global block gets its turn.
        if ($outcome !== 'failed') {
            $this->_globalCtaResolvedThisRun = true;
            $result['sharedCtaDecisions'][]  = ['shared_id' => $sharedId, 'action' => $outcome === 'locked' ? 'slot-locked' : 'slot'];
        }

        return $outcome !== 'failed';
    }

    /**
     * Writes the variable text onto a page's Matrix callToAction placeholder.
     * A re-sync always rewrites both (empty string when absent) so a stale
     * value never survives. Skipped, with one warning per run, when the
     * `callToAction` block has no such fields (a site that hasn't applied the
     * starter's project config yet).
     *
     * @param array $entry    The Matrix placeholder (by reference).
     * @param array $ctaBlock The raw block.
     * @param array &$result
     * @return void
     */
    private function _applySharedVariableToBlock(array &$entry, array $ctaBlock, array &$result): void
    {
        $config      = $this->_getConfig();
        $valueHandle = $config['ctaVariableValueField'] ?? 'ctaVariableValue';
        $srcHandle   = $config['ctaVariableSourceField'] ?? 'ctaVariableSource';
        $variable    = SharedCta::variable($ctaBlock);

        if (!$this->_ctaBlockHasField($valueHandle) || !$this->_ctaBlockHasField($srcHandle)) {
            if (($variable['value'] !== '' || $variable['source'] !== '') && !$this->_variableFieldWarned) {
                $this->_variableFieldWarned = true;
                $result['warnings'][] = "Fields '{$valueHandle}' / '{$srcHandle}' not found on the 'callToAction' block — the Call to Action's variable text was not written. Apply the starter's project config.";
            }

            return;
        }

        $entry['fields'][$valueHandle] = $variable['value'];
        $entry['fields'][$srcHandle]   = $variable['source'];
    }

    /**
     * The element id of the live shared entry for a shared_id, or null.
     * Memoised per run; the memo is updated whenever this run writes one.
     *
     * @param string $sharedId
     * @return int|null
     */
    private function _sharedEntryId(string $sharedId): ?int
    {
        if (!array_key_exists($sharedId, $this->_sharedCtaMemo)) {
            $this->_sharedCtaMemo[$sharedId] = $this->_lookupSharedCtaEntryId($sharedId);
        }

        return $this->_sharedCtaMemo[$sharedId];
    }

    /**
     * Element ids a per-page CTA must never adopt or overwrite: the global CTA
     * entry plus every shared Call to Action entry.
     *
     * @return int[]
     */
    private function _protectedCtaEntryIds(): array
    {
        $ids      = $this->_sharedCtaEntryIds();
        $globalId = $this->_getGlobalCtaEntryId();

        if ($globalId !== null) {
            $ids[] = $globalId;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Every element id in contentiq_shared_cta_syncs (memoised per run).
     *
     * @return int[]
     */
    private function _sharedCtaEntryIds(): array
    {
        if ($this->_sharedCtaIds === null) {
            $this->_sharedCtaIds = $this->_loadSharedCtaEntryIds();
        }

        return $this->_sharedCtaIds;
    }

    /**
     * Craft seam: the shared entry id for a shared_id (map row AND a live,
     * non-trashed entry), or null. A row pointing at a deleted entry counts as
     * missing.
     *
     * @param string $sharedId
     * @return int|null
     */
    protected function _lookupSharedCtaEntryId(string $sharedId): ?int
    {
        $elementId = (new Query())
            ->select(['entry_id'])
            ->from('{{%contentiq_shared_cta_syncs}}')
            ->where(['shared_id' => $sharedId])
            ->scalar();

        if ($elementId === false || $elementId === null) {
            return null;
        }

        return Entry::find()->id((int)$elementId)->status(null)->exists() ? (int)$elementId : null;
    }

    /**
     * Craft seam: every element id in the shared map.
     *
     * @return int[]
     */
    protected function _loadSharedCtaEntryIds(): array
    {
        return array_map(
            'intval',
            (new Query())->select(['entry_id'])->from('{{%contentiq_shared_cta_syncs}}')->column(),
        );
    }

    /**
     * Craft seam: creates (or, for the CTA page import, updates) the shared
     * entry and records its map row.
     *
     * When created by a HOST block ($viaHost), the entry also gets an UNLOCKED
     * contentiq_entry_syncs row keyed to the CTA page id, so the CTA page's own
     * later sync can overwrite this fallback copy (the page then auto-locks it).
     *
     * @param string   $sharedId
     * @param int|null $existingId Entry to update, or null to create.
     * @param string   $title
     * @param array    $fieldValues
     * @param bool     $viaHost
     * @param array    &$result
     * @return int|null The entry id, or null on failure (warning recorded).
     */
    protected function _saveSharedCtaEntry(string $sharedId, ?int $existingId, string $title, array $fieldValues, bool $viaHost, array &$result): ?int
    {
        $section   = Craft::$app->entries->getSectionByHandle(SharedCta::SECTION_HANDLE);
        $entryType = Craft::$app->entries->getEntryTypeByHandle(SharedCta::ENTRY_TYPE_HANDLE);

        if ($section === null || $entryType === null) {
            $result['warnings'][] = "Section '" . SharedCta::SECTION_HANDLE . "' or entry type '" . SharedCta::ENTRY_TYPE_HANDLE . "' not found — shared Call to Action skipped.";

            return null;
        }

        $entry = $existingId !== null ? Entry::find()->id($existingId)->status(null)->one() : null;
        $isNew = $entry === null;

        if ($isNew) {
            $entry            = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId    = $entryType->id;
            $entry->siteId    = Craft::$app->getSites()->getPrimarySite()->id;
        }

        $entry->title = $title;
        $entry->setFieldValues($fieldValues);

        if (!Craft::$app->getElements()->saveElement($entry, false)) {
            $errors = implode(', ', $entry->getFirstErrors());
            $result['warnings'][] = "Failed to save shared Call to Action '{$title}': {$errors}";
            Craft::warning("ContentIQImporter: shared CTA save failed: {$errors}", __METHOD__);

            return null;
        }

        $db  = Craft::$app->getDb();
        $now = Db::prepareDateForDb(new \DateTime());

        $mapped = (new Query())->from('{{%contentiq_shared_cta_syncs}}')->where(['shared_id' => $sharedId])->exists();

        if ($mapped) {
            $db->createCommand()->update(
                '{{%contentiq_shared_cta_syncs}}',
                ['entry_id' => $entry->id, 'dateUpdated' => $now],
                ['shared_id' => $sharedId],
            )->execute();
        } else {
            $db->createCommand()->insert('{{%contentiq_shared_cta_syncs}}', [
                'shared_id'   => $sharedId,
                'entry_id'    => $entry->id,
                'dateCreated' => $now,
                'dateUpdated' => $now,
            ])->execute();
        }

        $this->_sharedCtaIds = null;

        if ($viaHost && $isNew) {
            $hasSyncRow = (new Query())->from('{{%contentiq_entry_syncs}}')->where(['element_id' => $entry->id])->exists();

            if (!$hasSyncRow) {
                $db->createCommand()->insert('{{%contentiq_entry_syncs}}', [
                    'element_id'        => $entry->id,
                    'locked'            => false,
                    'synced_at'         => $now,
                    'notes'             => '',
                    'contentiq_page_id' => SharedCta::pageIdFromSharedId($sharedId),
                    'sort_order'        => 0,
                ])->execute();
            }
        }

        return (int)$entry->id;
    }

    /**
     * Craft seam: whether the Matrix `callToAction` entry type has a field.
     *
     * @param string $handle
     * @return bool
     */
    protected function _ctaBlockHasField(string $handle): bool
    {
        $type = Craft::$app->entries->getEntryTypeByHandle('callToAction');

        return $type?->getFieldLayout()?->getFieldByHandle($handle) !== null;
    }

    /**
     * Craft seam: deletes the stale (page_id, block_id) per-page CTA map row
     * of a block that is now shared. The old per-page entry is orphaned.
     *
     * @param int    $pageId
     * @param string $blockId
     * @return void
     */
    protected function _deleteStaleCtaMap(int $pageId, string $blockId): void
    {
        Craft::$app->getDb()->createCommand()->delete(
            '{{%contentiq_cta_syncs}}',
            ['page_id' => $pageId, 'block_id' => $blockId],
        )->execute();
    }

    private const GLOBAL_SLOT_LOCKED_WARNING = 'Global CTA not updated — globals are locked and a global Call to Action is already chosen.';

    /**
     * Craft seam: true when the global CTA slot already holds an entry AND the
     * globals are locked — the only case where the slot is left alone. Shared
     * by the real relate and the dry run so both decide the same.
     */
    protected function _globalSlotLocked(): bool
    {
        $config    = $this->_getConfig();
        $setHandle = $config['globalContentSet'] ?? 'globalContent';
        $ctaHandle = $config['globalChooseCtaField'] ?? 'globalChooseCallToAction';
        $globalSet = Craft::$app->getGlobals()->getSetByHandle($setHandle);

        if ($globalSet === null || $globalSet->getFieldLayout()?->getFieldByHandle($ctaHandle) === null) {
            return false;
        }

        return $globalSet->getFieldValue($ctaHandle)->status(null)->one() !== null && $this->_globalsLocked();
    }

    /**
     * Craft seam: relates globalContent.globalChooseCallToAction to a shared
     * entry and writes the global variable fields.
     *
     * The globals-consent lock gates only OVERWRITING an already-chosen slot,
     * exactly like the unshared global CTA (see _resolveGlobalCtaEntry()).
     * Missing set/field is a run-invariant configuration warning.
     *
     * @param int   $entryId  The shared entry.
     * @param array $variable {value, source} from SharedCta::variable().
     * @param array &$result
     * @return string 'saved' | 'locked' | 'unavailable' (claims the run) | 'failed' (does not).
     */
    protected function _relateGlobalSlotToSharedEntry(int $entryId, array $variable, array &$result): string
    {
        $config          = $this->_getConfig();
        $globalSetHandle = $config['globalContentSet'] ?? 'globalContent';
        $ctaFieldHandle  = $config['globalChooseCtaField'] ?? 'globalChooseCallToAction';
        $valueHandle     = $config['globalCtaVariableValueField'] ?? 'globalCtaVariableValue';
        $sourceHandle    = $config['globalCtaVariableSourceField'] ?? 'globalCtaVariableSource';

        $globalSet = Craft::$app->getGlobals()->getSetByHandle($globalSetHandle);

        if ($globalSet === null) {
            $result['warnings'][] = "Global set '{$globalSetHandle}' not found — global CTA not applied.";

            return 'unavailable';
        }

        $layout = $globalSet->getFieldLayout();

        if ($layout?->getFieldByHandle($ctaFieldHandle) === null) {
            $result['warnings'][] = "Field '{$ctaFieldHandle}' not found on the '{$globalSetHandle}' global set — global CTA not applied.";

            return 'unavailable';
        }

        if ($this->_globalSlotLocked()) {
            $result['warnings'][] = self::GLOBAL_SLOT_LOCKED_WARNING;

            return 'locked';
        }

        $globalSet->setFieldValue($ctaFieldHandle, [$entryId]);

        if ($layout->getFieldByHandle($valueHandle) !== null && $layout->getFieldByHandle($sourceHandle) !== null) {
            $globalSet->setFieldValue($valueHandle, $variable['value']);
            $globalSet->setFieldValue($sourceHandle, $variable['source']);
        } elseif ($variable['value'] !== '' || $variable['source'] !== '') {
            $result['warnings'][] = "Fields '{$valueHandle}' / '{$sourceHandle}' not found on the '{$globalSetHandle}' global set — the global Call to Action's variable text was not written.";
        }

        if (!Craft::$app->getElements()->saveElement($globalSet, false)) {
            $errors = implode(', ', $globalSet->getFirstErrors());
            $result['warnings'][] = "Failed to relate shared CTA entry to '{$globalSetHandle}': {$errors}";
            Craft::warning("ContentIQImporter: shared global CTA relation save failed: {$errors}", __METHOD__);

            return 'failed';
        }

        $this->_globalCtaEntryIdLooked = false;

        return 'saved';
    }

    /**
     * Extracts a CTA entry's title from its first heading node.
     *
     * Pure — no Craft dependency — shared by _resolveCtaEntry() (its dry-run
     * lookup and its real create/update path) and _resolveGlobalCtaEntry().
     *
     * @param array $ctaBlock The raw call_to_action block from the JSON.
     * @return string Defaults to 'Call to Action' when no heading node is present.
     */
    private function _extractCtaTitle(array $ctaBlock): string
    {
        $nodes = is_array($ctaBlock['fields']['nodes'] ?? null) ? $ctaBlock['fields']['nodes'] : [];

        foreach ($nodes as $node) {
            if (($node['type'] ?? '') === 'heading' && !empty($node['text'])) {
                return (string)$node['text'];
            }
        }

        return 'Call to Action';
    }

    /**
     * Classifies a call_to_action block's routing destination from its
     * ContentIQ `fields.source` label: 'page' (the pre-existing per-page
     * inline block) or 'global' (the shared footer CTA — see
     * _resolveCtaBlocks()/_resolveGlobalCtaEntry()).
     *
     * An absent `source` key defaults to 'global' — mirrors ContentiQ's own
     * default (app/Support/ProseMirrorBlockBuilder.php::serialiseCta()'s
     * `$source = 'global'` parameter default), not re-decided here. Pure — no
     * Craft dependency — covered directly by tests/run-transforms.php.
     *
     * @param array $ctaBlock The raw call_to_action block from the JSON.
     * @return string 'page' or 'global'.
     */
    private function _ctaSource(array $ctaBlock): string
    {
        $source = $ctaBlock['fields']['source'] ?? 'global';

        return $source === 'page' ? 'page' : 'global';
    }

    /**
     * Builds a CTA entry's field values (richText/image/desktopBackgroundImage/
     * actionButtons) from a ContentIQ call_to_action block.
     *
     * The content-mapping core shared by both CTA destinations:
     *   - the per-page callToActionEntry _resolveCtaEntry() creates/updates
     *     (fields.source === 'page', the original path).
     *   - the single shared entry _resolveGlobalCtaEntry() creates/updates
     *     (fields.source === 'global').
     *
     * See docs/block-mapping.md#cta-entry-creation.
     *
     * @param array $ctaBlock The raw call_to_action block from the JSON.
     * @param bool  $dryRun
     * @param array &$result  Result array — images appended (image downloads only).
     * @return array<string, mixed> Field values ready for setFieldValues().
     */
    private function _buildCtaContentValues(array $ctaBlock, bool $dryRun, array &$result): array
    {
        $fields = $ctaBlock['fields'] ?? [];
        $nodes  = is_array($fields['nodes'] ?? null) ? $fields['nodes'] : [];

        // Separate ctaButton nodes (→ actionButtons Matrix) from content nodes (→ richText).
        // ContentIQ sends buttons as ctaButton nodes in fields.nodes (same pattern as faq/price_list).
        $contentNodes      = [];
        $actionButtonsData = [];
        $btnCounter        = 0;

        foreach ($nodes as $node) {
            if (($node['type'] ?? '') === 'ctaButton') {
                $label  = (string)($node['label'] ?? '');
                $url    = (string)($node['url'] ?? '');
                $target = $node['target'] ?? null;
                $assetId = ContentIQImporter::$plugin->nodes->assetIdForKey($node['asset'] ?? null);

                if ($label !== '' || $url !== '' || !empty($node['asset'])) {
                    $actionButtonsData['new' . (++$btnCounter)] = [
                        'type'   => 'actionButton',
                        'fields' => [
                            'actionButton' => [LinkHelper::hyperButtonLink($label, $url, $target, $assetId)],
                        ] + $this->_labelContentFields($node, $result),
                    ];
                }
            } else {
                $contentNodes[] = $node;
            }
        }

        // Build field values.
        $ctaFieldValues = [];

        // richText — render content nodes only (ctaButton nodes excluded above).
        $ctaFieldValues['richText'] = ContentIQImporter::$plugin->nodes->render($contentNodes);

        // image — import if present.
        $imageData = $fields['image'] ?? null;
        if (is_array($imageData) && !empty($imageData['url'])) {
            $imageResult = ContentIQImporter::$plugin->images->importFromField($imageData, $dryRun);
            $this->_warnImageFailed($imageData, $imageResult, $dryRun, $result);

            // Item-level context (a Step A self-heal drop, or a relocation
            // whose physical file wasn't found) — non-fatal, but must reach
            // the page report, not just the Craft log.
            if (!empty($imageResult['warning'])) {
                $result['warnings'][] = $imageResult['warning'];
            }

            if ($imageResult !== null && $imageResult['id'] !== null) {
                $ctaFieldValues['image'] = [$imageResult['id']];
                $result['images'][] = ['filename' => $imageResult['filename'], 'reused' => $imageResult['reused']];
            }
        }

        // desktopBackgroundImage — import background_image if present.
        $bgImageData = $fields['background_image'] ?? null;
        if (is_array($bgImageData) && !empty($bgImageData['url'])) {
            $bgResult = ContentIQImporter::$plugin->images->importFromField($bgImageData, $dryRun);
            $this->_warnImageFailed($bgImageData, $bgResult, $dryRun, $result);

            if (!empty($bgResult['warning'])) {
                $result['warnings'][] = $bgResult['warning'];
            }

            if ($bgResult !== null && $bgResult['id'] !== null) {
                $ctaFieldValues['desktopBackgroundImage'] = [$bgResult['id']];
                $result['images'][] = ['filename' => $bgResult['filename'], 'reused' => $bgResult['reused']];
            }
        }

        // actionButtons — prefer ctaButton nodes; fall back to legacy flat fields.buttons array.
        if (empty($actionButtonsData)) {
            $actionButtonsData = $this->_buildActionButtons($fields['buttons'] ?? [], $result);
        }

        if (!empty($actionButtonsData)) {
            $ctaFieldValues['actionButtons'] = $actionButtonsData;
        }

        return $ctaFieldValues;
    }

    /**
     * Resolves every CTA block referenced by a built matrixData array, routing
     * each by _ctaSource(). Shared by importPage() (ordinary pages/homepage)
     * and _buildBlockFieldValues() (collection children carrying blocks[]) so
     * every entry point routes CTA blocks identically — see
     * docs/import-pipeline.md.
     *
     * 'page'   — unchanged pre-existing behaviour: _resolveCtaEntry() creates/
     *            updates a per-page callToActionEntry and patches its id into
     *            the placeholder's chooseCallToAction field.
     * 'global' — the placeholder is dropped from $matrixData (and its
     *            $blockKeyConsumption entry, kept in lockstep so
     *            preserveBlockIdentity's _recordBlockSyncMap() zip stays
     *            aligned — see its docblock) entirely, so no inline block is
     *            written; a routingNotes line records the routing — never
     *            blockNotes, which is reserved for ContentIQ's own
     *            payload-authored block.notes and persists to
     *            contentiq_entry_syncs.notes (see SyncJob::run()/
     *            CpController::actionWidgetSync()) — the shared entry itself
     *            is created/updated by _resolveGlobalCtaEntry(), gated on
     *            globals consent (docs/globals.md).
     *
     * The caller is told, via the tri-state return value, what to do with the
     * page's own callToAction.showGlobalCallToAction lightswitch: ON
     * when ≥1 block routed 'global' this run (wins even alongside 'page'
     * ones — a page can carry both); OFF when every CTA block routed 'page'
     * and none routed 'global' (the page supplies its own CTA, so the shared
     * footer one has nothing to add); untouched (null) when $ctaBlocks was
     * empty — a page with no CTA blocks at all must never touch a field an
     * editor may have set by hand. The OFF decision gets the same
     * routingNotes/warnings treatment as the ON one — one line, once per page
     * (not per block, since it's a single aggregate decision over every CTA
     * block rather than a property of any one of them) — see the loop below.
     *
     * Dry run: only shared-linked blocks (`fields.shared_id`) are resolved, via
     * _resolveSharedHostBlock()/_resolveSharedGlobalCta() with writes gated, so
     * the dry run reports the same decisions as a real run (relate / would
     * create / dangling omit + warning / global first-wins discard — all
     * recorded in $result['sharedCtaDecisions']). $matrixData is not touched
     * and null is returned. Per-page and legacy-global blocks stay unreported
     * on a dry run, as before.
     *
     * @param array<string, array> $matrixData Built matrix data (byref — global-
     *                              routed placeholders are removed).
     * @param array<string|int, string[]> $blockKeyConsumption byref — MatrixBuilder::build()'s
     *                              emitted-key => payload-block-id(s) map, kept in
     *                              lockstep with $matrixData.
     * @param array $ctaBlocks      Raw call_to_action blocks, in MatrixBuilder::build() order.
     * @param array &$result        Result array — warnings/images/routingNotes appended.
     * @param bool  $dryRun
     * @param int|null $pageId
     * @return bool|null true (ON) when ≥1 CTA block routed 'global'; false (OFF)
     *                    when ≥1 routed 'page' and none routed 'global'; null
     *                    (leave the field untouched) when there were no CTA
     *                    blocks at all.
     */
    private function _resolveCtaBlocks(
        array &$matrixData,
        array &$blockKeyConsumption,
        array $ctaBlocks,
        array &$result,
        bool $dryRun,
        ?int $pageId,
    ): ?bool {
        if (empty($ctaBlocks)) {
            return null;
        }

        if ($dryRun) {
            foreach ($ctaBlocks as $ctaBlock) {
                if (SharedCta::sharedId($ctaBlock) === null) {
                    continue;
                }

                if ($this->_ctaSource($ctaBlock) === 'global') {
                    $this->_resolveSharedGlobalCta($ctaBlock, $result, true);
                } else {
                    $this->_resolveSharedHostBlock($ctaBlock, $result, true);
                }
            }

            return null;
        }

        $ctaIndex = 0;

        // Per-page claim set — see _resolveCtaEntry()'s docblock for why this
        // exists. Only relevant to 'page'-routed blocks.
        $claimedCtaElementIds = [];
        $globalKeysToRemove   = [];
        $hasGlobalCta         = false;
        $hasPageCta           = false;

        foreach ($matrixData as $key => &$entry) {
            if (empty($entry['_cta'])) {
                continue;
            }

            unset($entry['_cta']);

            if (!isset($ctaBlocks[$ctaIndex])) {
                $ctaIndex++;
                continue;
            }

            $ctaBlock = $ctaBlocks[$ctaIndex];
            $ctaIndex++;

            // Linked to a shared Call to Action entry (export 1.9.0).
            if (SharedCta::sharedId($ctaBlock) !== null) {
                if ($this->_ctaSource($ctaBlock) === 'global') {
                    // The site-wide slot relates to the shared entry; the page
                    // still drops its inline block and flips the footer switch.
                    $globalKeysToRemove[] = $key;

                    if ($this->_resolveSharedGlobalCta($ctaBlock, $result, false)) {
                        $hasGlobalCta = true;

                        $note                   = 'Call to Action → global footer CTA (shared entry)';
                        $existingNotes          = $result['routingNotes'] ?? '';
                        $result['routingNotes'] = $existingNotes === '' ? $note : $existingNotes . "\n\n" . $note;
                    }

                    continue;
                }

                $resolved = $this->_resolveSharedHostBlock($ctaBlock, $result, $dryRun);

                if ($resolved['entryId'] === null) {
                    // Dangling link-only host (G7) or a failed create: the
                    // block is omitted; the warning is already on $result.
                    $globalKeysToRemove[] = $key;
                    continue;
                }

                $hasPageCta = true;
                $entry['fields']['chooseCallToAction'] = [$resolved['entryId']];
                $this->_applySharedVariableToBlock($entry, $ctaBlock, $result);

                // The block is shared now: its old per-page entry is orphaned
                // (release note) and must not be re-adopted later.
                $blockId = isset($ctaBlock['id']) && $ctaBlock['id'] !== '' ? (string)$ctaBlock['id'] : null;
                if ($pageId !== null && $pageId > 0 && $blockId !== null) {
                    $this->_deleteStaleCtaMap($pageId, $blockId);
                }

                continue;
            }

            if ($this->_ctaSource($ctaBlock) === 'global') {
                $hasGlobalCta         = true;
                $globalKeysToRemove[] = $key;

                $this->_resolveGlobalCtaEntry($ctaBlock, $result);

                // routingNotes only — deliberately NOT blockNotes (that key is
                // reserved for ContentIQ's own payload-authored block.notes,
                // which persist to contentiq_entry_syncs.notes/the sidebar
                // widget; a plugin-generated routing message must never land
                // there) and NOT warnings (this routing is expected behaviour,
                // not an actionable problem, and warnings drive run/page
                // status — SyncJob::run()/CpController's $hasWarnings both
                // gate on `!empty($result['warnings'])`, and any non-empty
                // warnings flips the whole run to 'warnings'). Absent
                // `fields.source` defaults to 'global' (_ctaSource()), so
                // pushing this into warnings previously stamped nearly every
                // legacy sync (anything not yet opted into 'page') as
                // warning-laden. Both result.twig and sync-result.twig render
                // routingNotes as a neutral info line alongside blockNotes and
                // warnings — see docs/import-pipeline.md. Genuine problems in
                // this path (globals locked, missing field/set — see
                // _resolveGlobalCtaEntry()) still push to $result['warnings']
                // and are untouched by this change.
                $note                    = 'Call to Action → global footer CTA';
                $existingNotes           = $result['routingNotes'] ?? '';
                $result['routingNotes']  = $existingNotes === '' ? $note : $existingNotes . "\n\n" . $note;

                continue;
            }

            $hasPageCta = true;

            $ctaEntryId = $this->_resolveCtaEntry($ctaBlock, $result, $dryRun, $pageId, $claimedCtaElementIds);

            if ($ctaEntryId !== null) {
                $entry['fields']['chooseCallToAction'] = [$ctaEntryId];
            }
        }
        unset($entry);

        foreach ($globalKeysToRemove as $key) {
            unset($matrixData[$key], $blockKeyConsumption[$key]);
        }

        if ($hasGlobalCta) {
            return true;
        }

        if ($hasPageCta) {
            // Single page-level note (not per-block, unlike the 'global'
            // branch above) — the lightswitch decision is an aggregate over
            // every CTA block on the page, not a property of any one block.
            // routingNotes only — same reasoning as the 'global' branch
            // above: never blockNotes (reserved for payload-authored
            // block.notes, which persist to contentiq_entry_syncs.notes),
            // and never warnings — this is the expected OFF outcome for any
            // page whose CTA blocks are all 'page'-source, not an actionable
            // problem. Pushing it into warnings previously flipped run/page
            // status to 'warnings' (see SyncJob::run()/CpController's
            // $hasWarnings, both gated on `!empty($result['warnings'])`) for
            // completely routine pages, burying real warnings in noise. See
            // docs/import-pipeline.md.
            $note                    = 'Page CTA → global footer CTA disabled';
            $existingNotes           = $result['routingNotes'] ?? '';
            $result['routingNotes']  = $existingNotes === '' ? $note : $existingNotes . "\n\n" . $note;

            return false;
        }

        return null;
    }

    /**
     * Creates or updates the SHARED global call-to-action entry from a
     * `fields.source === 'global'` CTA block, and relates it on
     * globalContent.globalChooseCallToAction (handles configurable — see
     * _getConfig()'s 'globalContentSet'/'globalChooseCtaField' keys).
     *
     * Globals-consent locked (contentiq_globals_sync.locked — missing row ⇒
     * locked, the safe default; see _globalsLocked()) only gates an
     * OVERWRITE of an ALREADY-related global CTA entry, not the creation of
     * the very first one: an empty globalChooseCallToAction slot has nothing
     * for the lock to protect, and a page whose callToAction.
     * showGlobalCallToAction is ON renders nothing until that slot is filled
     * — see docs/globals.md. So the lock is checked AFTER the current
     * relation is read (below), and only bites when a live related entry
     * already exists; locked-with-nothing-related falls through and creates/
     * relates the first one same as if globals were unlocked. The page's own
     * callToAction.showGlobalCallToAction lightswitch is set by the CALLER
     * regardless (_resolveCtaBlocks()) — that write is page-scoped, already
     * consented via the page's own unlock, unlike this method's two
     * site-wide writes.
     *
     * Identity is NOT contentiq_cta_syncs — that table means per-page
     * ownership (see docs/import-pipeline.md), which doesn't apply to a
     * single shared entry. Instead, globalContent's CURRENT
     * globalChooseCallToAction relation is read fresh on the first call of
     * the run: if it already points at a live entry, that entry's content is
     * updated in place (subject to the lock check above); otherwise a new
     * callsToAction entry is created (same construction as the page path)
     * and related — never subject to the lock, since nothing existed to
     * protect.
     *
     * FIRST ONE WINS (product ruling): two 'global'-labelled CTA blocks in
     * one run resolve to ONE entry, but only the FIRST block processed this
     * run actually writes anything — see $_globalCtaResolvedThisRun. The
     * run is claimed by the first block that either saves the shared entry,
     * hits a run-invariant configuration warning (missing global set/field/
     * section — every later block would fail identically, so that warning
     * fires once per run), or finds an existing relation locked (also
     * run-invariant within this run, since discarding leaves that relation
     * — and therefore the same locked verdict — untouched for every later
     * block). A first block whose entry save fails on its OWN content does
     * not claim the run, so the next 'global' block gets its turn. Once
     * claimed, every subsequent 'global' CTA block in the same run is
     * discarded outright (title/content ignored, no entry save, no
     * global-set save, no warning) before any of the work below runs; the
     * caller (_resolveCtaBlocks()) still applies the page-level
     * callToAction.showGlobalCallToAction linkage for those later
     * pages regardless — that's a page-scoped decision independent of which
     * page's content the shared entry ended up carrying.
     * $_globalCtaResolvedThisRun is reset per run by beginRun().
     *
     * @param array $ctaBlock The raw call_to_action block (fields.source === 'global').
     * @param array &$result  Result array — warnings/images appended.
     * @return void
     */
    private function _resolveGlobalCtaEntry(array $ctaBlock, array &$result): void
    {
        if ($this->_globalCtaResolvedThisRun) {
            // Not the first 'global' CTA block this run — the first one
            // already created/updated the shared entry (or hit a run-
            // invariant configuration warning, or a locked-with-existing-
            // relation skip, that this block would hit identically).
            // Discard this block's title/content silently: no save, no
            // repeated warning.
            return;
        }

        $config           = $this->_getConfig();
        $globalSetHandle  = $config['globalContentSet'] ?? 'globalContent';
        $ctaFieldHandle   = $config['globalChooseCtaField'] ?? 'globalChooseCallToAction';

        $globalSet = Craft::$app->getGlobals()->getSetByHandle($globalSetHandle);

        if ($globalSet === null) {
            $this->_globalCtaResolvedThisRun = true;
            $result['warnings'][] = "Global set '{$globalSetHandle}' not found — global CTA not applied.";

            return;
        }

        $globalLayout = $globalSet->getFieldLayout();

        if ($globalLayout?->getFieldByHandle($ctaFieldHandle) === null) {
            $this->_globalCtaResolvedThisRun = true;
            $result['warnings'][] = "Field '{$ctaFieldHandle}' not found on the '{$globalSetHandle}' global set — global CTA not applied.";

            return;
        }

        // Read the current relation fresh every call — see docblock above for
        // why this (not contentiq_cta_syncs) is this method's identity source.
        $entry = $globalSet->getFieldValue($ctaFieldHandle)->status(null)->one();

        // The lock only protects an ALREADY-chosen global CTA from being
        // overwritten — an empty slot has nothing to protect, so an unlocked
        // OR relation-less run both fall through to create/update below.
        if ($entry !== null && $this->_globalsLocked()) {
            $this->_globalCtaResolvedThisRun = true;
            $result['warnings'][] = 'Global CTA not updated — globals are locked and a global Call to Action is already chosen.';

            return;
        }

        // The slot currently relates a SHARED entry (owned by its Call to
        // Action page): never overwrite it with this block's content. Create a
        // separate global entry and relate that instead (globals are unlocked
        // here, or the lock check above already returned).
        if ($entry !== null && in_array((int)$entry->id, $this->_sharedCtaEntryIds(), true)) {
            $entry = null;
        }

        $title          = $this->_extractCtaTitle($ctaBlock);
        $ctaFieldValues = $this->_buildCtaContentValues($ctaBlock, false, $result);

        if ($entry === null) {
            $section   = Craft::$app->entries->getSectionByHandle('callsToAction');
            $entryType = Craft::$app->entries->getEntryTypeByHandle('callToActionEntry');

            if ($section === null || $entryType === null) {
                $this->_globalCtaResolvedThisRun = true;
                $result['warnings'][] = "Section 'callsToAction' or entry type 'callToActionEntry' not found — global CTA not applied.";

                return;
            }

            $entry = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId    = $entryType->id;
            $entry->siteId    = Craft::$app->getSites()->getPrimarySite()->id;
        }

        // Unlike _resolveCtaEntry()'s page path (which never renames an
        // already-matched entry — see its docblock), the global entry's
        // title IS part of its content update, both create and update.
        $entry->title = $title;
        $entry->setFieldValues($ctaFieldValues);

        if (!Craft::$app->getElements()->saveElement($entry, false)) {
            $errors = implode(', ', $entry->getFirstErrors());
            $result['warnings'][] = "Failed to save global CTA entry '{$title}': {$errors}";
            Craft::warning("ContentIQImporter: global CTA entry save failed: {$errors}", __METHOD__);

            // Content-dependent failure — do NOT claim the run; the next
            // 'global' block gets its turn (see docblock).
            return;
        }

        // The shared entry now carries this block's content — claim the
        // run so every later 'global' block is discarded.
        $this->_globalCtaResolvedThisRun = true;

        $globalSet->setFieldValue($ctaFieldHandle, [$entry->id]);
        $this->_clearGlobalCtaVariable($globalSet, $config);

        if (Craft::$app->getElements()->saveElement($globalSet, false)) {
            // The relation just changed — clear the memo so
            // _getGlobalCtaEntryId() re-reads it fresh next call instead of
            // returning a stale (or never-looked-up) id to a page later in
            // this same run — see _resolveCtaEntry()'s poisoned-mapping guard.
            $this->_globalCtaEntryIdLooked = false;
        } else {
            $errors = implode(', ', $globalSet->getFirstErrors());
            $result['warnings'][] = "Failed to relate global CTA entry to '{$globalSetHandle}': {$errors}";
            Craft::warning("ContentIQImporter: global CTA relation save failed: {$errors}", __METHOD__);
        }
    }

    /**
     * A non-shared global CTA takes the slot: blank the variable text fields so
     * a previous shared CTA's value never rides along. Missing fields are fine.
     *
     * @param \craft\elements\GlobalSet $globalSet
     * @param array $config
     * @return void
     */
    private function _clearGlobalCtaVariable($globalSet, array $config): void
    {
        $layout = $globalSet->getFieldLayout();

        foreach (['globalCtaVariableValueField' => 'globalCtaVariableValue', 'globalCtaVariableSourceField' => 'globalCtaVariableSource'] as $key => $default) {
            $handle = $config[$key] ?? $default;

            if ($layout?->getFieldByHandle($handle) !== null) {
                $globalSet->setFieldValue($handle, '');
            }
        }
    }

    /**
     * Id of the entry currently related through the global set's
     * `globalChooseCtaField` (handles from _getConfig() — same lookup
     * _resolveGlobalCtaEntry() performs when reading the current relation),
     * or null when nothing is related, or the global set/field can't be
     * resolved.
     *
     * Memoised per run on $_globalCtaEntryId/$_globalCtaEntryIdLooked, reset
     * by beginRun(). _resolveGlobalCtaEntry() clears the memo right after it
     * relates a new entry, so this always reflects the id a page later in
     * the same run would actually collide with — see _resolveCtaEntry()'s
     * poisoned-mapping guard, the only caller.
     *
     * @return int|null
     */
    private function _getGlobalCtaEntryId(): ?int
    {
        if ($this->_globalCtaEntryIdLooked) {
            return $this->_globalCtaEntryId;
        }

        $this->_globalCtaEntryIdLooked = true;
        $this->_globalCtaEntryId       = null;

        $config          = $this->_getConfig();
        $globalSetHandle = $config['globalContentSet'] ?? 'globalContent';
        $ctaFieldHandle  = $config['globalChooseCtaField'] ?? 'globalChooseCallToAction';

        $globalSet = Craft::$app->getGlobals()->getSetByHandle($globalSetHandle);

        if ($globalSet === null) {
            return null;
        }

        $globalLayout = $globalSet->getFieldLayout();

        if ($globalLayout?->getFieldByHandle($ctaFieldHandle) === null) {
            return null;
        }

        $this->_globalCtaEntryId = $globalSet->getFieldValue($ctaFieldHandle)->status(null)->one()?->id;

        return $this->_globalCtaEntryId;
    }

    /**
     * Whether the single globals-sync row is locked — mirrors
     * SyncJob::_globalsLocked() exactly (same table, same missing-row-is-
     * locked default) so the CTA global-routing gate always agrees with the
     * Sync screen's globals consent, regardless of which entry point
     * (SyncJob, CP upload, CLI, sidebar widget) is importing — see
     * docs/globals.md.
     *
     * @return bool
     */
    private function _globalsLocked(): bool
    {
        $row = (new Query())
            ->select(['locked'])
            ->from('{{%contentiq_globals_sync}}')
            ->one();

        // craft\db\Query::one() returns null when no row matches — globals
        // have never been consented to. Treat as locked (the safe default).
        if ($row === null) {
            return true;
        }

        return (bool)$row['locked'];
    }

    /**
     * Builds the callToAction.showGlobalCallToAction field value for a
     * page whose CTA blocks this run resolved a lightswitch intent for — see
     * _resolveCtaBlocks()'s decision table ($showGlobal is its tri-state
     * return value narrowed to bool by the caller, which never calls this
     * method at all for the null/"no CTA blocks" case).
     *
     * Read-modify-write is free here: craft\fields\ContentBlock's own save
     * path (ContentBlock::_createContentBlockFromSerializedData()) fetches
     * the entry's EXISTING nested content-block element and only overwrites
     * the handles present in the 'fields' array returned below — every
     * sibling field (notably callToActionLayout) is left exactly as the
     * editor set it, so this deliberately omits every handle but
     * showGlobalCallToAction rather than reading/re-writing it.
     *
     * Defensively probes both layers before writing — mirrors the 1.22.0
     * staging-field lesson and _buildHeroInnerFields()'s heroStyle guard: an
     * unrecognised handle inside a ContentBlock's nested 'fields' array
     * throws yii\base\UnknownPropertyException, which Craft's own save path
     * does NOT catch (only InvalidFieldException) — so this is load-bearing,
     * not defensive dead code.
     *   1. The outer field (config['footerCtaField'], default
     *      'callToAction') must exist on $ownerFieldLayout and be a
     *      ContentBlock field.
     *   2. Its own nested field layout must have the inner handle
     *      (config['footerCtaShowGlobalField'], default 'showGlobalCallToAction').
     * Either miss returns null (nothing written) — never a crash, per the
     * plugin's "absent field ⇒ skip, don't fail" doctrine
     * (docs/import-pipeline.md#field-layout-filtering-before-setfieldvalues).
     * Whether it also warns is asymmetric on $showGlobal: turning the switch
     * ON and finding nothing to turn on is worth a per-page warning (content
     * that should have routed to the footer silently didn't) — turning it
     * OFF and finding nothing is silent, because there's nothing to disable
     * and collection children (case studies/team) routinely carry
     * 'page'-source CTA blocks with no callToAction field at all;
     * warning on every one of those would be spam, not signal.
     *
     * Takes $config as a parameter (the caller's already-resolved _getConfig()
     * result — same convention as _resolveSeoFields()) rather than calling
     * _getConfig() itself, so this stays testable without a Craft bootstrap
     * (see tests/run-transforms.php) — _getConfig() needs Craft::$app.
     *
     * @param \craft\models\FieldLayout|null $ownerFieldLayout The destination entry type's field layout.
     * @param array $config Merged contentiq config (defaults + project overrides).
     * @param array &$result Result array — a warning is appended only when $showGlobal
     *                        is true and the field/handle is missing (see above).
     * @param bool $showGlobal The lightswitch value to write — true (ON) when the
     *                        page carried a 'global'-source CTA block this run,
     *                        false (OFF) when it carried only 'page'-source ones.
     * @return array<string, mixed>|null
     */
    private function _buildFooterGlobalCtaField(?FieldLayout $ownerFieldLayout, array $config, array &$result, bool $showGlobal): ?array
    {
        $footerCtaHandle  = $config['footerCtaField'] ?? 'callToAction';
        $showGlobalHandle = $config['footerCtaShowGlobalField'] ?? 'showGlobalCallToAction';

        $footerCtaField = $ownerFieldLayout?->getFieldByHandle($footerCtaHandle);

        if (!$footerCtaField instanceof ContentBlock) {
            if ($showGlobal) {
                $result['warnings'][] = "Field '{$footerCtaHandle}' not found on this entry type — global CTA lightswitch not set.";
            }

            return null;
        }

        $footerCtaInnerLayout = $footerCtaField->getFieldLayout();

        if ($footerCtaInnerLayout?->getFieldByHandle($showGlobalHandle) === null) {
            if ($showGlobal) {
                $result['warnings'][] = "Field '{$showGlobalHandle}' not found on '{$footerCtaHandle}' — global CTA lightswitch not set.";
            }

            return null;
        }

        // Re-verified against vendor/craftcms/cms/src/fields/ContentBlock.php
        // ::_createContentBlockFromSerializedData() (2026-09-21): it fetches
        // the EXISTING ContentBlockElement before applying this array's
        // 'fields', so a sibling handle omitted here (callToActionLayout)
        // keeps its already-saved value — no read-modify-write needed on our
        // side, only the handle(s) actually returned below are ever touched.
        return [
            $footerCtaHandle => [
                'fields' => [
                    $showGlobalHandle => $showGlobal,
                ],
            ],
        ];
    }

    /**
     * Upserts a contentiq_cta_syncs row ((page_id, block_id) → element_id).
     *
     * @param int    $pageId
     * @param string $blockId
     * @param int    $elementId
     * @return void
     */
    private function _upsertCtaMap(int $pageId, string $blockId, int $elementId): void
    {
        $now = Db::prepareDateForDb(new \DateTime());
        $db  = Craft::$app->getDb();

        $exists = (new Query())
            ->from('{{%contentiq_cta_syncs}}')
            ->where(['page_id' => $pageId, 'block_id' => $blockId])
            ->exists();

        if ($exists) {
            $db->createCommand()->update(
                '{{%contentiq_cta_syncs}}',
                ['element_id' => $elementId, 'dateUpdated' => $now],
                ['page_id' => $pageId, 'block_id' => $blockId],
            )->execute();

            return;
        }

        $db->createCommand()->insert('{{%contentiq_cta_syncs}}', [
            'page_id'     => $pageId,
            'block_id'    => $blockId,
            'element_id'  => $elementId,
            'dateCreated' => $now,
            'dateUpdated' => $now,
        ])->execute();
    }

    /**
     * The `labelContent` field value for one actionButton row: the button's
     * `label_content` runs as a JSON string, or '' when the label holds no
     * chip (a re-sync always rewrites it, so a stale value never survives).
     * Returns an empty array — writes nothing — when the `actionButton` entry
     * type has no `labelContent` field; if label_content did arrive, that is
     * warned once per run. `label` still goes to the Hyper link text.
     *
     * @param array  $button  A ctaButton node or a buttons[] item.
     * @param array  &$result
     * @return array<string, string>
     */
    private function _labelContentFields(array $button, array &$result): array
    {
        $runs = $button['label_content'] ?? null;
        $has  = is_array($runs) && $runs !== [];

        if (!$this->_actionButtonHasLabelContentField()) {
            if ($has && !$this->_labelContentFieldWarned) {
                $this->_labelContentFieldWarned = true;
                $result['warnings'][] = "The actionButton entry type has no labelContent field, so buttons show their example text instead of each page's text. Apply the starter's project config to add it.";
            }

            return [];
        }

        return ['labelContent' => $has ? (string)json_encode($runs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : ''];
    }

    /**
     * Craft seam: whether the `actionButton` entry type has the `labelContent`
     * field (a site that hasn't applied the starter's project config yet does
     * not). Tests override this.
     *
     * @return bool
     */
    protected function _actionButtonHasLabelContentField(): bool
    {
        return ContentIQImporter::$plugin->matrixBuilder->entryTypeHasField('actionButton', 'labelContent');
    }

    /**
     * Builds the actionButtons Matrix field data from a ContentIQ flat buttons array.
     *
     * Each button becomes an actionButton entry with a Hyper actionButton field.
     * Buttons where both label and URL are empty are skipped.
     *
     * `label_content` (a chip inside the label) is written to `labelContent`
     * — see _labelContentFields().
     *
     * @param array $buttons [{label, url, label_content?}, ...]
     * @param array &$result Result array — a missing-field warning lands here.
     * @return array<string, array> Matrix data keyed by 'new1', 'new2', etc.
     */
    private function _buildActionButtons(array $buttons, array &$result = []): array
    {
        $matrixData = [];
        $counter    = 0;

        foreach ($buttons as $button) {
            if (!is_array($button)) {
                continue;
            }

            $label  = (string)($button['label'] ?? '');
            $url    = (string)($button['url'] ?? '');
            $target = $button['target'] ?? null;
            $assetId = ContentIQImporter::$plugin->nodes->assetIdForKey($button['asset'] ?? null);

            if ($label === '' && $url === '' && empty($button['asset'])) {
                continue;
            }

            $matrixData['new' . (++$counter)] = [
                'type'   => 'actionButton',
                'fields' => [
                    'actionButton' => [LinkHelper::hyperButtonLink($label, $url, $target, $assetId)],
                ] + $this->_labelContentFields($button, $result),
            ];
        }

        return $matrixData;
    }

    /**
     * Builds the block-driven portion of an entry's field values: Matrix field
     * data from `blocks`, the hero ContentBlock field, and CTA routing (see
     * _resolveCtaBlocks()) for call_to_action blocks — per-page
     * callToActionEntry creation/patching for `fields.source === 'page'`
     * blocks, callToAction/global-entry routing for `'global'` ones
     * (and callToAction.showGlobalCallToAction forced OFF when only
     * `'page'`-source blocks were found — see _resolveCtaBlocks()'s tri-state
     * return value).
     *
     * Shared by standard pages and by collection children that carry a
     * non-empty `blocks[]` (the routing decision — whether to call this at all
     * — is made by the caller; see _importCollectionChild()). Mutates $result
     * with blocks/images/cardRefs/warnings/blockNotes taken from the actual
     * MatrixBuilder run, so the import/sync report reflects what was really
     * written rather than the _emptyResult() skeleton's placeholders.
     * routingNotes is mutated separately, by _resolveCtaBlocks() below — see
     * its docblock for why routing messages never land in blockNotes.
     *
     * CTA routing is skipped when $dryRun is true — a dry run must not write
     * callToActionEntry rows or the global set (matches the page path's
     * previous behaviour, where the whole CTA step sat after the dry-run
     * early return).
     *
     * @param array            $data              Decoded top-level JSON object for the page (or collection child).
     * @param bool             $dryRun            If true, skips image downloads and CTA entry writes.
     * @param array            &$result           Result array, mutated with blocks/images/cardRefs/warnings/blockNotes/routingNotes.
     * @param FieldLayout|null $targetFieldLayout The destination entry type's field layout — drives the
     *                                             hero shape probe (§7.5; see _detectHeroShape()). Pages,
     *                                             homepage, and collection children each pass their own
     *                                             resolved entry type's layout; null falls back to the
     *                                             ContentBlock shape.
     * @param array            &$blockKeyConsumptionOut  Out param — MatrixBuilder::build()'s emitted-key
     *                                             => payload-block-id(s) map (post-CTA-routing), for the
     *                                             caller to pass into _writeNestedActionButtons() after
     *                                             the entry saves.
     * @param array            &$pendingNestedButtonsOut Out param — MatrixBuilder::build()'s
     *                                             pendingNestedButtons side channel (see its docblock),
     *                                             for the same caller/purpose.
     * @return array<string, mixed> Field values keyed by the Matrix field handle
     *         (config['matrixField']) and, when a hero block is present, either
     *         'enableHero'/'hero' (ContentBlock shape) or 'enableHero'/'heroTitle'/etc
     *         (flat shape — see _buildHeroField()).
     */
    private function _buildBlockFieldValues(
        array $data,
        bool $dryRun,
        array &$result,
        ?FieldLayout $targetFieldLayout = null,
        array &$blockKeyConsumptionOut = [],
        array &$pendingNestedButtonsOut = [],
    ): array {
        $config = $this->_getConfig();
        $slug   = $result['slug'];

        ContentIQImporter::$plugin->matrixBuilder->prepare($config);

        $blocks = $data['blocks'] ?? [];

        // Extract hero block before passing to MatrixBuilder.
        // CTA blocks pass through MatrixBuilder (it skips them with a report)
        // and are resolved separately below, once it's known whether this is
        // a dry run.
        $heroBlock     = null;
        $ctaBlocks     = [];
        $contentBlocks = [];
        foreach ($blocks as $block) {
            $blockType = $block['type'] ?? '';
            if ($blockType === 'hero') {
                $heroBlock = $block;
            } else {
                if ($blockType === 'call_to_action') {
                    $ctaBlocks[] = $block;
                }
                $contentBlocks[] = $block;
            }
        }

        // Collect block notes (page note first) for the sidebar widget.
        $result['blockNotes'] = implode("\n\n", $this->_collectNoteLines($data, $blocks));

        // Stable ContentIQ page id — needed by build() for standalone-card
        // identity, and reused by CTA routing below.
        $pageId = isset($data['document']['id']) ? (int)$data['document']['id'] : null;

        $built = ContentIQImporter::$plugin->matrixBuilder->build($contentBlocks, $dryRun, $slug, [], $this->_pageNotes($data), $pageId);

        $result['blocks']   = $built['blockReport'];
        $result['images']   = $built['imageReport'];
        $result['cardRefs'] = $built['cardRefs'] ?? [];  // Deferred card refs for SyncJob pass 2
        $result['warnings'] = array_merge($result['warnings'], $built['warnings'] ?? []);

        // Both pages and homepage use the same hero ContentBlock field; a
        // collection child's blocks[] can carry one too. §7.5 — article/
        // caseStudy/team use a *flat* handle shape instead of the ContentBlock
        // shape on some sites (see _buildHeroField()'s shape probe).
        $heroData = $heroBlock !== null
            ? $this->_buildHeroField($heroBlock, $dryRun, $targetFieldLayout, $result, $config)
            : null;

        // Resolve CTA blocks — same routing as importPage() (see its step 10):
        // 'page'-source blocks create/update a per-page callToActionEntry and
        // patch the matrixData placeholder; 'global'-source blocks drop the
        // placeholder entirely and route to the shared footer CTA instead.
        // A dry run reports the shared-host decisions only — no writes.
        $matrixData            = $built['matrixData'];
        $blockKeyConsumption   = $built['blockKeyConsumption'] ?? [];
        $footerGlobalCtaIntent = null;

        // On a dry run only the shared-host decisions are reported (no writes).
        $footerGlobalCtaIntent = $this->_resolveCtaBlocks(
            $matrixData,
            $blockKeyConsumption,
            $ctaBlocks,
            $result,
            $dryRun,
            $pageId,
        );

        // Out params for the caller's post-save _writeNestedActionButtons()
        // call (see this method's docblock) — set after CTA routing, so they
        // reflect the same pruned key set $matrixData/$fieldValues end up with.
        $blockKeyConsumptionOut   = $blockKeyConsumption;
        $pendingNestedButtonsOut  = $built['pendingNestedButtons'] ?? [];

        $matrixHandle = $config['matrixField'] ?? 'contentBlocks';

        $fieldValues = array_merge(
            [$matrixHandle => $matrixData],
            $heroData ?? [],
            $footerGlobalCtaIntent !== null
                ? ($this->_buildFooterGlobalCtaField($targetFieldLayout, $config, $result, $footerGlobalCtaIntent) ?? [])
                : [],
        );

        return $fieldValues;
    }

    /**
     * §7.6.1 guard 2 / §7.7 — pure warning-message builder for the "this write
     * is about to clear/replace previously non-empty content" checks.
     *
     * Kept separate from the Craft calls that fetch $existing's current field
     * values (a couple of getFieldValue() calls in _importCollectionChild())
     * so the actual "was this destructive" judgement is unit-testable without
     * a Craft bootstrap (see tests/run-transforms.php).
     *
     * @param bool        $contentWasNonEmpty Whether contentField held content before this write.
     * @param bool        $headingWasNonEmpty Whether headingField held content before this write.
     * @param int         $existingBlockCount How many blocks the target Matrix field held before this write.
     * @param string      $contentFieldHandle
     * @param string|null $headingFieldHandle
     * @param string      $matrixHandle
     * @param bool        $contentReplacedWithBodyText Whether contentField is being written with
     *                    non-empty, explicitly-marked Body Text content this run, rather than
     *                    cleared to '' — changes the contentField warning's wording only.
     * @param mixed       $existingHeading    headingField's value before this write; compared
     *                    with $newHeading as plain text (it may be a rich-text field).
     * @param string      $newHeading         What headingField is being written with ('' = cleared).
     * @return string[]
     */
    private function _buildBlockOwnershipWarnings(
        bool $contentWasNonEmpty,
        bool $headingWasNonEmpty,
        int $existingBlockCount,
        string $contentFieldHandle,
        ?string $headingFieldHandle,
        string $matrixHandle,
        bool $contentReplacedWithBodyText,
        mixed $existingHeading = '',
        string $newHeading = '',
    ): array {
        $warnings = [];

        if ($contentWasNonEmpty) {
            $warnings[] = $contentReplacedWithBodyText
                ? "Blocks now own this page — replacing previously non-empty '{$contentFieldHandle}' field with Body Text content."
                : "Blocks now own this page — clearing previously non-empty '{$contentFieldHandle}' field.";
        }

        if ($headingWasNonEmpty && $headingFieldHandle !== null) {
            if ($newHeading === '') {
                $warnings[] = "Blocks now own this page's heading — clearing previously non-empty '{$headingFieldHandle}' field.";
            } elseif ($this->_headingText($newHeading) !== $this->_headingText($existingHeading)) {
                $warnings[] = "Blocks now own this page — replacing previously non-empty '{$headingFieldHandle}' field with the Body Text heading.";
            }
        }

        if ($existingBlockCount > 0) {
            $warnings[] = "Content Blocks field '{$matrixHandle}' already holds {$existingBlockCount} block(s) not written by this importer "
                . "— this sync will replace them wholesale with new element IDs.";
        }

        return $warnings;
    }

    /**
     * A headline as plain text, for comparison: tags stripped, entities
     * decoded. '' for a value that can't be read as a string.
     */
    private function _headingText(mixed $value): string
    {
        if (!is_scalar($value) && !$value instanceof \Stringable) {
            return '';
        }

        return trim(html_entity_decode(strip_tags((string)$value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * spec/INLINE-IMAGES-SPEC.md §3.2 — scans a raw ProseMirror doc's
     * TOP-LEVEL nodes only (mirrors NodesRenderer::renderDocument()'s own
     * top-level loop, and the same "top-level images only" scope — a
     * nested image inside a list/blockquote is out of scope, same as the
     * renderer, and is neither rendered nor warned about) for `image` nodes
     * whose `attrs.key` is missing from `$assetIds`. Used by
     * _importCollectionChild() to raise one warning per missing key on a
     * real run — NodesRenderer itself is pure/stateless and raises none.
     *
     * @param array $doc      Raw ProseMirror doc or its content array — same shape renderDocument() accepts.
     * @param array $assetIds Storage key => Craft asset id (from _importPageAssets()).
     * @return string[] Missing storage keys, in document order.
     */
    private function _missingInlineImageKeys(array $doc, array $assetIds): array
    {
        $nodes = $doc['content'] ?? (isset($doc['type']) ? [] : $doc);

        if (!is_array($nodes)) {
            return [];
        }

        $missing = [];

        foreach ($nodes as $node) {
            if (!is_array($node) || ($node['type'] ?? '') !== 'image') {
                continue;
            }

            $key = (string)($node['attrs']['key'] ?? '');

            if ($key !== '' && !isset($assetIds[$key])) {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    /**
     * §7.6/§7.6.1 (rulings O2/O4) — builds the contentField/headingField
     * portion of a collection child's field values.
     *
     * Pure decision, deliberately separated from the Craft-touching parts of
     * _importCollectionChild() so it's unit-testable without a Craft bootstrap
     * (see tests/run-transforms.php):
     *
     *   - blocks present (O2/O4): contentField takes the editor's explicitly-
     *     marked Body Text, or '' EXPLICITLY when there is none (also what an
     *     older ContentiQ deployment, sending blocks[] with no `content` key,
     *     produces). headingField (when configured) is always written:
     *       - no hero block and the Body Text has an H1: the H1 is lifted into
     *         headingField and left out of the body, so it isn't shown twice.
     *       - a hero block (it owns the heading), no H1, or no such field on
     *         the layout: '' EXPLICITLY, so
     *         a prior content-only sync's stale heading can't linger. The
     *         body renders unstripped.
     *     _filterToValidFields() makes the write harmless where a handle is
     *     absent from the target layout.
     *   - blocks absent: unchanged pre-§7.1 behaviour — optionally lift the
     *     first H1 out of the ProseMirror doc into headingField, then render
     *     the (possibly H1-stripped) doc into contentField.
     *
     * @param array       $content             The document.content ProseMirror doc, or the blocks[]
     *                                         Body Text doc (or [] when neither applies).
     * @param bool        $hasBlocks           Whether this collection child carries non-empty blocks[].
     * @param string      $contentFieldHandle
     * @param string|null $headingFieldHandle
     * @param array       $assetIds            Storage key => Craft asset id, for
     *                    NodesRenderer::renderDocument()'s inline-image arm
     *                    (spec/INLINE-IMAGES-SPEC.md §3.2) — see _importPageAssets().
     * @param array       $blocks              The wire blocks[], read only to spot a hero block.
     * @param bool        $headingFieldExists  Whether the entry type's layout has headingField.
     *                    With blocks, the H1 is only lifted when it does, so it can't be lost.
     * @return array<string, string>
     */
    private function _buildCollectionChildContentFields(
        array $content,
        bool $hasBlocks,
        string $contentFieldHandle,
        ?string $headingFieldHandle,
        array $assetIds = [],
        array $blocks = [],
        bool $headingFieldExists = true,
    ): array {
        // Same hero test as importPage() and _buildBlockFieldValues().
        $hasHeroBlock = false;
        foreach ($blocks as $block) {
            if (($block['type'] ?? '') === 'hero') {
                $hasHeroBlock = true;
            }
        }

        // With blocks, headingField is always written: '' unless lifted below.
        $fieldValues = $hasBlocks && $headingFieldHandle !== null ? [$headingFieldHandle => ''] : [];

        if ($headingFieldHandle !== null && !$hasHeroBlock && (!$hasBlocks || $headingFieldExists)) {
            $extracted = ContentIQImporter::$plugin->nodes->extractHeading($content, 1);

            if (($extracted['text'] ?? '') !== '') {
                $fieldValues[$headingFieldHandle] = $extracted['text'];
                $content = $extracted['doc'];
            }
        }

        $fieldValues[$contentFieldHandle] = !empty($content)
            ? ContentIQImporter::$plugin->nodes->renderDocument($content, $assetIds)
            : '';

        return $fieldValues;
    }

    /**
     * §7.5 shape probe — inspects the destination entry type's field layout to
     * decide which hero shape to emit, rather than assuming either.
     *
     * - A field handled 'hero' that is actually a craft\fields\ContentBlock
     *   instance → 'contentblock' shape.
     * - Otherwise, a field handled 'heroTitle' present anywhere on the layout
     *   → 'flat' shape (article/caseStudy/team).
     * - Neither found (or no layout given, e.g. a caller that hasn't been
     *   updated to pass one) → falls back to 'contentblock', matching this
     *   method's pre-§7.5 hardcoded behaviour. _filterToValidFields() drops
     *   the resulting handles harmlessly if the entry type truly has neither.
     *
     * @param FieldLayout|null $fieldLayout
     * @return string 'contentblock'|'flat'
     */
    private function _detectHeroShape(?FieldLayout $fieldLayout): string
    {
        if ($fieldLayout === null) {
            return 'contentblock';
        }

        if ($fieldLayout->getFieldByHandle('hero') instanceof ContentBlock) {
            return 'contentblock';
        }

        if ($fieldLayout->getFieldByHandle('heroTitle') !== null) {
            return 'flat';
        }

        return 'contentblock';
    }

    /**
     * Whether a fetched field value counts as "non-empty" for the guard-2
     * warning checks above. Handles the shapes _importCollectionChild() reads
     * off an existing entry: CKEditor field data (HtmlFieldData — stringifies
     * to raw HTML), PlainText strings, and arrays (Assets/Matrix-ish values,
     * though Matrix is counted separately via ->count()).
     *
     * Pure — no Craft dependency — unit-testable directly.
     *
     * @param mixed $value
     * @return bool
     */
    private function _isFieldValueNonEmpty(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        if (is_array($value)) {
            return !empty($value);
        }

        // Can't be read as a string, so assume it holds something.
        if (is_object($value) && !$value instanceof \Stringable) {
            return true;
        }

        return trim(strip_tags((string)$value)) !== '';
    }
}
