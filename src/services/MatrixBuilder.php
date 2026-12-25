<?php

namespace matrixcreate\contentiqimporter\services;

use Craft;
use craft\fields\ContentBlock;
use matrixcreate\contentiqimporter\ContentIQImporter;
use matrixcreate\contentiqimporter\helpers\AssetFolderPath;
use matrixcreate\contentiqimporter\helpers\CardTitle;
use matrixcreate\contentiqimporter\helpers\LinkHelper;
use matrixcreate\contentiqimporter\helpers\Testimonials;
use yii\base\Component;

/**
 * Builds the Matrix field data array from ContentIQ blocks.
 *
 * Each block maps to an outer Craft contentBlocks entry type that contains a nested
 * inner Matrix field. The mapping is defined in config/defaults.php and can be
 * overridden per-project via blockOverrides in config/contentiq.php.
 *
 * Structure per block mapping:
 *   outerType   — handle of the Craft contentBlocks entry type
 *   outerFields — fields set directly on the outer entry (e.g. layout dropdowns)
 *   innerMatrix — nested Matrix: outerField, innerType, mode (single|repeated|grouped), fields
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.0.0
 */
class MatrixBuilder extends Component
{
    // Public Properties
    // =========================================================================

    /**
     * Overrides the live entry-type field-layout probe used by
     * {@see _entryTypeHasField()}.
     *
     * Signature: `fn(string $entryTypeHandle, string $fieldHandle): bool`. The
     * entry type handle may be `entryType:contentBlockHandle` to probe a ContentBlock's nested layout. Only
     * set by the standalone test runner, which has no Craft application to ask.
     *
     * @var callable|null
     */
    public $entryTypeFieldProbe = null;

    // Private Properties
    // =========================================================================

    /**
     * Resolved mapping (defaults merged with any blockOverrides), built once.
     *
     * @var array<string, array>|null
     */
    private ?array $_mapping = null;

    /**
     * Memoized {@see _entryTypeHasField()} answers, keyed `entryType:fieldHandle`.
     *
     * @var array<string, bool>
     */
    private array $_entryTypeFields = [];

    /**
     * User-facing warnings raised while building the current blocks array.
     *
     * Reset at the start of every {@see build()} call and returned under the
     * `warnings` key so ImportService can merge them into the page result.
     *
     * @var string[]
     */
    private array $_warnings = [];

    /**
     * Whether this run's `assetFolderStrategy` is `'sitemap'` — mirrors
     * `ImportService::_preparePageAssetTargets()`'s own `$isSitemap` derivation
     * from the same config key. Image Gallery folder mode (`assetFolder`
     * handler) only works under `'sitemap'`: under `'flat'` every page shares
     * one asset folder, so a gallery's `folder` would point at a folder
     * holding every page's images. See `_handleAssetFolder()`.
     *
     * @var bool
     */
    private bool $_isSitemap = false;

    /**
     * ContentIQ document.id of the page being built (null/0 = unknown). Set per
     * {@see build()} call; standalone cards need it for their identity key.
     *
     * @var int|null
     */
    private ?int $_pageId = null;

    /**
     * Payload block id (or synthetic `cards-N`) of the cards block currently
     * being built. Set by {@see build()} just before each {@see _buildBlock()}.
     *
     * @var string|null
     */
    private ?string $_blockId = null;

    /**
     * The internal definition a Testimonials listing takes (never a wire type).
     *
     * @var array|null
     */
    private ?array $_testimonialsListingMapping = null;

    /**
     * Whether the "standalone Cards section missing — falling back" warning
     * has been raised yet. Deliberately NOT reset per build(): it fires once
     * per run (the builder is a singleton), not once per page.
     *
     * @var bool
     */
    private bool $_standaloneFallbackWarned = false;

    /**
     * Set by {@see _buildStandaloneDetectedCards()}: the block just built
     * (re)wrote its standalone cards, so {@see build()} must not prune them.
     *
     * @var bool
     */
    private bool $_cardsWritten = false;

    // Public Methods
    // =========================================================================

    /**
     * Initialises the builder with the merged block mapping.
     *
     * @param array $config Merged contentiq config (defaults + project overrides).
     * @return void
     */
    public function prepare(array $config): void
    {
        $defaults  = require dirname(__DIR__) . '/config/defaults.php';
        $overrides = $config['blockOverrides'] ?? [];

        // content_types is page-routing config, not a block mapping — drop it here.
        unset($defaults['content_types']);

        // Overrides replace entire block definitions — not merged at field level.
        $this->_mapping = array_replace($defaults, $overrides);

        // 'testimonials_listing' is an internal definition (a collection_listing
        // of the testimonials collection), never a wire block type: pull it out
        // of the type map so a block of that type is unknown like any other.
        $this->_testimonialsListingMapping = $this->_mapping['testimonials_listing'] ?? null;
        unset($this->_mapping['testimonials_listing']);

        $this->_isSitemap = ($config['assetFolderStrategy'] ?? 'flat') === 'sitemap';
    }

    /**
     * Returns the resolved 'textBlockNestedButtons' config (defaults.php
     * merged with any blockOverrides, via the same prepare() call every
     * other mapping goes through — see docs/block-mapping.md "Text blocks —
     * nested action buttons"). Read by ImportService::_writeNestedActionButtons()
     * after the owner entry saves, so both the build-time decision (this
     * class) and the post-save write (ImportService) agree on the same
     * entry/matrix/hyper field handles without ImportService re-deriving its
     * own copy of the defaults+overrides merge.
     *
     * @return array{enabled?: bool, entryType?: string, matrixField?: string, blockEntryType?: string, hyperField?: string}
     */
    public function getTextBlockNestedButtonsConfig(): array
    {
        return $this->_mapping['textBlockNestedButtons'] ?? [];
    }

    /**
     * Returns the 'text' block mapping's `outerType` — the Craft
     * contentBlocks entry type handle a Text block becomes. Read by
     * ImportService::_deleteStaleNestedActionButtons() to identify which of
     * an entry's CURRENT top-level blocks are Text blocks, before that
     * sync's write replaces them (see that method's docblock for why this
     * sweep exists — craft\ckeditor\Field never cleans up its own nested
     * entries when its owner is soft-deleted).
     *
     * @return string|null Null only if the 'text' mapping itself was somehow
     *                      removed via blockOverrides (never true for the
     *                      shipped defaults.php).
     */
    public function getTextBlockOuterType(): ?string
    {
        return $this->_mapping['text']['outerType'] ?? null;
    }

    /**
     * Builds the Matrix field data array and the block report from a ContentIQ blocks array.
     *
     * DIFF-AWARE top-level identity (preserveBlockIdentity config flag, gated by the
     * caller — see ImportService::importPage()): when $existingBlockMap carries an
     * entry for a TOP-LEVEL, non-grouped block's stable `id`, that block's Matrix key
     * is emitted as the existing nested element id (an int) instead of 'new{N}', so
     * Craft UPDATES the existing nested entry in place rather than deleting and
     * recreating it (see docs/block-mapping.md "Matrix key format": integer keys are
     * treated as existing entry IDs). Grouped blocks and inner/nested blocks always
     * use 'new{N}' — see _resolveTopLevelKey() and the grouped branch below. When
     * $existingBlockMap is empty (the default), every key is 'new{N}' exactly as it
     * was before this feature existed — behaviour is byte-identical.
     *
     * @param array[] $blocks            ContentIQ `blocks` array from the JSON.
     * @param bool    $dryRun            If true, skips image downloads.
     * @param string  $hostPageSlug      The slug of the page being imported (for children mode parent==host detection).
     * @param array<string, int> $existingBlockMap Payload block `id` => existing nested element id for
     *                                   this owner entry (from contentiq_block_syncs). Empty unless the
     *                                   preserveBlockIdentity config flag is on AND the owner entry
     *                                   already exists — see ImportService::importPage().
     * @param string  $pageNotes         The page-level `document.notes` text (already a string; '' when absent).
     *                                   PREPENDED to every outer block entry's `contentiqNotes` — no site has a
     *                                   page-level notes field, so the page note rides on each block entry.
     * @param int|null $pageId           ContentIQ `document.id` of the page. Required for standalone Cards
     *                                   (identity key in contentiq_card_syncs); null/0 makes inline cards use
     *                                   the legacy nested-Matrix path.
     * @return array{
     *   matrixData: array<string, array>,
     *   blockReport: array<int, array{type: string, fields: string[], skipped: bool}>,
     *   imageReport: array<int, array{filename: string, reused: bool}>,
     *   cardRefs: array<int, array{blockIndex: int, mode: string, refs?: array, parent?: array}>,
     *   warnings: string[],
     *   blockKeyConsumption: array<string|int, string[]>,
     *   pendingNestedButtons: array<string|int, array{richText?: array, textBlocks?: array<string, array>}>
     * }
     */
    public function build(array $blocks, bool $dryRun = false, string $hostPageSlug = '', array $existingBlockMap = [], string $pageNotes = '', ?int $pageId = null): array
    {
        $matrixData           = [];
        $blockReport          = [];
        $imageReport          = [];
        $cardRefs             = [];  // Deferred card references (in-memory, never persisted to Craft)
        $blockKeyConsumption  = [];  // Emitted top-level key => payload block id(s) it represents
        // Text blocks' CTA buttons, when textBlockNestedButtons is enabled and
        // this isn't a dry run — outer Matrix key => {richText?, textBlocks?}
        // segment lists, consumed by ImportService::_writeNestedActionButtons()
        // AFTER the owner entry saves (a CKEditor nested entry needs a real
        // saved element id — see docs/block-mapping.md "Text blocks — nested
        // action buttons"). Empty unless MatrixBuilder actually emitted ≥1
        // button segment for a Text block this build() call.
        $pendingNestedButtons = [];
        $counter              = 0;
        $this->_warnings      = [];
        $this->_pageId        = $pageId;
        $this->_blockId       = null;
        $cardsOrdinal         = 0;      // Synthetic block ids for cards blocks without a payload `id`
        $cardsBlockIds        = [];     // Block ids of every cards block in this payload (prune-stale input)

        // Pre-process: group consecutive blocks that use 'grouped' mode.
        $processedBlocks = $this->_groupConsecutiveBlocks($blocks);

        foreach ($processedBlocks as $item) {
            $type = $item['type'] ?? '';

            // CTA blocks are handled by ImportService after MatrixBuilder runs.
            // We emit them as placeholders in matrixData so positioning is preserved.
            if ($type === 'call_to_action') {
                $counter++;
                $blockId = isset($item['id']) && $item['id'] !== '' ? (string)$item['id'] : null;
                [$key, $consumedBlockIds] = $this->_resolveTopLevelKey($blockId, $existingBlockMap, $counter, $matrixData);

                $matrixData[$key] = [
                    'type'   => 'callToAction',
                    'fields' => [],
                    '_cta'   => true,
                ];
                $blockKeyConsumption[$key] = $consumedBlockIds;
                $blockReport[] = ['type' => $type, 'fields' => ['chooseCallToAction'], 'skipped' => false];
                continue;
            }

            if (!isset($this->_mapping[$type])) {
                Craft::warning("Unknown ContentIQ block type '{$type}' — skipping.", __METHOD__);
                $blockReport[] = ['type' => $type, 'fields' => [], 'skipped' => true];
                continue;
            }

            $mapping = $this->_mapping[$type];

            // A Collection Listing of the Testimonials collection is the
            // Testimonials block, not a Collection Listing (export 1.10.0). Falls
            // back to the generic listing when this site has no Testimonials block
            // type (or it has no richText), so nothing is lost on an older starter.
            if ($type === 'collection_listing'
                && !isset($item['_groupedBlocks'])
                && Testimonials::isListing($item['fields'] ?? [])
                && $this->_testimonialsListingMapping !== null
                && $this->_entryTypeHasField((string)$this->_testimonialsListingMapping['outerType'], 'richText')
            ) {
                $mapping = $this->_testimonialsListingMapping;
            }

            // Default: no nested action-button rows for this block — only the
            // Text block's text_columns branch (inside _buildBlock()) ever
            // populates this. See docs/block-mapping.md "Text blocks —
            // nested action buttons".
            $nestedButtonsMeta = ['pending' => [], 'noteCount' => 0];

            // Grouped blocks arrive as a single item with a '_groupedBlocks' array.
            if (isset($item['_groupedBlocks'])) {
                [$outerFields, $innerMatrixData, $reportedFields] = $this->_buildGroupedBlock(
                    $mapping,
                    $item['_groupedBlocks'],
                    $imageReport,
                    $dryRun,
                );
            } else {
                $sourceFields = $item['fields'] ?? [];

                $this->_cardsWritten = false;

                if ($type === 'cards') {
                    $this->_blockId = isset($item['id']) && $item['id'] !== '' ? (string)$item['id'] : 'cards-' . (++$cardsOrdinal);
                    $cardsBlockIds[] = $this->_blockId;
                }

                [$outerFields, $innerMatrixData, $reportedFields, $blockCardRefs, $nestedButtonsMeta] = $this->_buildBlock(
                    $type,
                    $mapping,
                    $sourceFields,
                    $imageReport,
                    $dryRun,
                    $hostPageSlug,
                );

                // Collect deferred card references (kept in memory, never persisted to Craft)
                if (!empty($blockCardRefs)) {
                    $cardRefs[$counter] = array_merge(['blockIndex' => $counter], $blockCardRefs);

                    // Pass 2 needs the standalone-card identity key. A pages /
                    // host-parent children block owns no standalone cards, so
                    // drop any left from an earlier detected/fallback sync now;
                    // a deferred-parent children block is pruned in pass 2
                    // (resolved parent) or rewritten there (prose fallback).
                    if ($type === 'cards' && $this->_pageId > 0 && $this->_blockId !== null) {
                        $cardRefs[$counter]['pageId']  = $this->_pageId;
                        $cardRefs[$counter]['blockId'] = $this->_blockId;
                    }
                }

                // Every outcome other than "pass 1 wrote the cards" or "pass 2
                // will (re)write them for a deferred, named parent" leaves the
                // block owning no standalone cards: prune whatever an earlier
                // sync created (empty/host parent, pages mode, unknown mode).
                if ($type === 'cards' && $this->_pageId > 0 && $this->_blockId !== null
                    && !$this->_cardsWritten
                    && (string)($blockCardRefs['parent']['slug'] ?? '') === ''
                    && $this->standaloneCardsActive(false)
                ) {
                    $this->_reportCardPrune(
                        ContentIQImporter::$plugin->cards->pruneBlock($this->_pageId, $this->_blockId, 0, $this->getStandaloneCardsConfig(), $dryRun),
                        $dryRun,
                        "Cards block '{$this->_blockId}'",
                    );
                }
            }

            $allFields = array_merge($outerFields, $innerMatrixData);

            // Populate contentiqNotes from the page-level notes (prepended) and the block-level notes key.
            // For grouped blocks, combine notes from all blocks in the group.
            $notesSources = isset($item['_groupedBlocks'])
                ? array_column($item['_groupedBlocks'], 'notes')
                : [$item['notes'] ?? ''];
            $notes = implode("\n\n", array_filter(array_map('trim', $notesSources)));
            // Page-level notes lead; byte-identical to the block-only output when empty.
            $notes = implode("\n\n", array_filter([trim($pageNotes), $notes], static fn(string $n): bool => $n !== ''));
            if ($notes !== '') {
                $allFields['contentiqNotes'] = $notes;
            }

            $counter++;

            if (isset($item['_groupedBlocks'])) {
                // Grouped outer entries (e.g. consecutive text_and_media) always
                // recreate: identity would have to be keyed on the group as a
                // whole, and the grouping shape (which blocks merged together)
                // can change between syncs — an ambiguous case where a wrong-id
                // reuse would corrupt an unrelated block. A recreate here is safe
                // (today's behaviour); see docs/block-mapping.md "Text & Media grouping".
                $key              = 'new' . $counter;
                $consumedBlockIds = array_values(array_filter(array_map(
                    static fn(array $b): ?string => isset($b['id']) && $b['id'] !== '' ? (string)$b['id'] : null,
                    $item['_groupedBlocks'],
                )));
            } else {
                $blockId = isset($item['id']) && $item['id'] !== '' ? (string)$item['id'] : null;
                [$key, $consumedBlockIds] = $this->_resolveTopLevelKey($blockId, $existingBlockMap, $counter, $matrixData);
            }

            $matrixData[$key]          = ['type' => $mapping['outerType'], 'fields' => $allFields];
            $blockKeyConsumption[$key] = $consumedBlockIds;

            // Nested action-button rows for THIS block, keyed by the same
            // Matrix key just resolved above — ImportService zips this
            // against the owner's saved top-level blocks the same way
            // preserveBlockIdentity's _recordBlockSyncMap() does (order, not
            // key lookup — Craft preserves Matrix key emission order).
            if (!empty($nestedButtonsMeta['pending'])) {
                $pendingNestedButtons[$key] = $nestedButtonsMeta['pending'];
            }

            $innerCount = isset($item['_groupedBlocks']) ? count($item['_groupedBlocks']) : 1;
            $blockReportRow = [
                'type'   => $type,
                'fields' => array_values(array_unique($reportedFields)),
                'skipped' => false,
                'innerCount' => $innerCount,
            ];

            // Dry-run only — a real run's row count is implicit in the
            // written pendingNestedButtons segments above, not repeated here.
            if ($dryRun && ($nestedButtonsMeta['noteCount'] ?? 0) > 0) {
                $blockReportRow['note'] = sprintf(
                    '%d action button row(s) will be created as nested entries',
                    $nestedButtonsMeta['noteCount'],
                );
            }

            $blockReport[] = $blockReportRow;
        }

        // Cards that belonged to cards blocks no longer in this payload.
        if ($this->_pageId > 0 && $this->standaloneCardsActive(false)) {
            $this->_reportCardPrune(
                ContentIQImporter::$plugin->cards->pruneStale($this->_pageId, $cardsBlockIds, $this->getStandaloneCardsConfig(), $dryRun),
                $dryRun,
                'Removed cards blocks',
            );
        }

        $this->_pageId  = null;
        $this->_blockId = null;

        return [
            'matrixData'           => $matrixData,
            'blockReport'          => $blockReport,
            'imageReport'          => $imageReport,
            'cardRefs'             => $cardRefs,  // Deferred card refs (passed to ImportService, then SyncJob)
            'warnings'             => $this->_warnings,
            'blockKeyConsumption'  => $blockKeyConsumption,  // Emitted key => payload block id(s) — see ImportService::_recordBlockSyncMap()
            'pendingNestedButtons' => $pendingNestedButtons,  // Emitted key => {richText?, textBlocks?} segments — see ImportService::_writeNestedActionButtons()
        ];
    }

    // Private Methods
    // =========================================================================

    /**
     * Whether an entry type's field layout carries a field (memoised; honours
     * the test probe). Public face of {@see _entryTypeHasField()} for the
     * capability header and the importer's button-label write.
     *
     * @param string $entryTypeHandle Entry type handle ("type:blockHandle" probes a ContentBlock's own layout).
     * @param string $fieldHandle     Field handle.
     * @return bool
     */
    public function entryTypeHasField(string $entryTypeHandle, string $fieldHandle): bool
    {
        return $this->_entryTypeHasField($entryTypeHandle, $fieldHandle);
    }

    /**
     * Returns whether an entry type's field layout contains the given field.
     *
     * Used to probe layout shape before writing a handle that older starter
     * forks don't have. A failed lookup counts as "not there" — the caller
     * always has a legacy path to fall back to, and warns when it takes it.
     *
     * @param string $entryTypeHandle Handle of the entry type to inspect.
     * @param string $fieldHandle     Handle of the field being probed for.
     * @return bool
     */
    private function _entryTypeHasField(string $entryTypeHandle, string $fieldHandle): bool
    {
        $cacheKey = "{$entryTypeHandle}:{$fieldHandle}";

        if (isset($this->_entryTypeFields[$cacheKey])) {
            return $this->_entryTypeFields[$cacheKey];
        }

        if ($this->entryTypeFieldProbe !== null) {
            return $this->_entryTypeFields[$cacheKey] = (bool)($this->entryTypeFieldProbe)($entryTypeHandle, $fieldHandle);
        }

        try {
            // "entryType:contentBlockHandle" probes a field nested inside a
            // ContentBlock field's own layout (e.g. textAndMediaBlock:videoBlock).
            [$typeHandle, $blockHandle] = array_pad(explode(':', $entryTypeHandle, 2), 2, null);
            $layout = Craft::$app->getEntries()->getEntryTypeByHandle($typeHandle)?->getFieldLayout();

            if ($blockHandle !== null) {
                $blockField = $layout?->getFieldByHandle($blockHandle);
                $layout     = $blockField instanceof ContentBlock ? $blockField->getFieldLayout() : null;
            }

            $hasField = $layout?->getFieldByHandle($fieldHandle) !== null;
        } catch (\Throwable $e) {
            Craft::warning("ContentIQ could not inspect the '{$entryTypeHandle}' field layout: {$e->getMessage()}", __METHOD__);
            $hasField = false;
        }

        return $this->_entryTypeFields[$cacheKey] = $hasField;
    }

    /**
     * Records a user-facing warning unless the same one is already recorded.
     *
     * Layout-shape warnings would otherwise repeat once per block of that type.
     *
     * @param string $warning
     * @return void
     */
    private function _warnOnce(string $warning): void
    {
        if (in_array($warning, $this->_warnings, true)) {
            return;
        }

        Craft::warning($warning, __METHOD__);
        $this->_warnings[] = $warning;
    }

    /**
     * Resolves the Matrix key for a TOP-LEVEL, non-grouped block.
     *
     * When the block carries a stable payload `id` that has a live mapping in
     * $existingBlockMap (i.e. preserveBlockIdentity is on and this owner has a
     * recorded nested element for that block id), returns that element id as
     * the key so Craft UPDATES the existing nested entry in place. Otherwise —
     * feature off, no stable id, no mapping row, or a defensive guard trips —
     * falls back to the standard 'new{counter}' recreate key (today's
     * behaviour).
     *
     * Defensive guards (never trust the map blindly — a wrong-id reuse is
     * corruption, a recreate is merely a missed optimisation):
     *   - the mapped value must be a genuine positive int;
     *   - the resulting key must not already be in use by another block this
     *     build() call (would mean two payload block ids mapped to the same
     *     nested element — a bookkeeping error upstream).
     * Both fall back to 'new{counter}' and log a warning.
     *
     * RESIDUAL RISK (documented, not checked here): this does NOT verify the
     * mapped element is still the same Craft entry TYPE as this block would
     * produce (e.g. the block's type changed at the same position between
     * syncs). MatrixBuilder has no cheap way to check a live element's type
     * without an extra Craft query per top-level block — flagged as a
     * live-validation risk; see docs/block-mapping.md "DIFF-AWARE Matrix writes".
     *
     * @param string|null               $blockId          The block's stable payload id, or null if absent.
     * @param array<string, int>        $existingBlockMap block_id => nested element id, for this owner.
     * @param int                       $counter          Current 'new' counter value (already incremented for this item).
     * @param array<string|int, array>  $matrixData       Matrix data assembled so far this build() call (key-collision guard).
     * @return array{0: string|int, 1: string[]} [key, consumedBlockIds]
     */
    private function _resolveTopLevelKey(?string $blockId, array $existingBlockMap, int $counter, array $matrixData): array
    {
        $fallback = ['new' . $counter, $blockId !== null ? [$blockId] : []];

        if ($blockId === null || !isset($existingBlockMap[$blockId])) {
            return $fallback;
        }

        $mappedId = $existingBlockMap[$blockId];

        if (!is_int($mappedId) || $mappedId <= 0) {
            Craft::warning("ContentIQ: block id '{$blockId}' has a non-positive-int mapped element id — falling back to recreate.", __METHOD__);

            return $fallback;
        }

        if (array_key_exists($mappedId, $matrixData)) {
            Craft::warning("ContentIQ: block id '{$blockId}' maps to element {$mappedId}, already used by another block this sync — falling back to recreate.", __METHOD__);

            return $fallback;
        }

        return [$mappedId, [$blockId]];
    }

    /**
     * Groups consecutive blocks that use 'grouped' mode into a single entry.
     *
     * Consecutive blocks of the same type where the mapping has mode 'grouped'
     * are merged into one item with a '_groupedBlocks' array. All other blocks
     * pass through unchanged.
     *
     * @param array[] $blocks
     * @return array[]
     */
    private function _groupConsecutiveBlocks(array $blocks): array
    {
        $result     = [];
        $groupBuffer = [];
        $groupType   = null;

        foreach ($blocks as $block) {
            $type    = $block['type'] ?? '';
            $mapping = $this->_mapping[$type] ?? null;
            $mode    = $mapping['innerMatrix']['mode'] ?? null;

            if ($mode === 'grouped' && $type === $groupType) {
                // Continue the current group.
                $groupBuffer[] = $block;
                continue;
            }

            // Flush any pending group.
            if (!empty($groupBuffer)) {
                $result[] = [
                    'type'            => $groupType,
                    '_groupedBlocks'  => $groupBuffer,
                ];
                $groupBuffer = [];
                $groupType   = null;
            }

            if ($mode === 'grouped') {
                // Start a new group.
                $groupBuffer = [$block];
                $groupType   = $type;
            } else {
                $result[] = $block;
            }
        }

        // Flush final group.
        if (!empty($groupBuffer)) {
            $result[] = [
                'type'            => $groupType,
                '_groupedBlocks'  => $groupBuffer,
            ];
        }

        return $result;
    }

    /**
     * Builds outer fields and inner Matrix data for a grouped set of blocks.
     *
     * Each block in the group becomes one inner entry. Outer fields are taken
     * from the first block only (they're typically the same across the group).
     *
     * @param array   $mapping       Block mapping definition from defaults.php.
     * @param array[] $groupedBlocks Array of ContentIQ blocks to merge.
     * @param array   &$imageReport
     * @param bool    $dryRun
     * @return array{0: array, 1: array, 2: string[]}
     */
    private function _buildGroupedBlock(
        array $mapping,
        array $groupedBlocks,
        array &$imageReport,
        bool $dryRun,
    ): array {
        $outerFields    = [];
        $reportedFields = [];

        // Resolve outer fields from the first block only.
        $firstSourceFields = $groupedBlocks[0]['fields'] ?? [];
        foreach ($mapping['outerFields'] ?? [] as $contentiqKey => [$craftHandle, $handlerType]) {
            $value    = $firstSourceFields[$contentiqKey] ?? null;
            $resolved = $this->_resolveFieldByHandler($handlerType, $craftHandle, $value, $imageReport, $dryRun);

            foreach ($resolved as $handle => $fieldValue) {
                $outerFields[$handle] = $fieldValue;
                $reportedFields[]     = $handle;
            }
        }

        $innerConfig = $mapping['innerMatrix'] ?? null;

        if ($innerConfig === null) {
            return [$outerFields, [], $reportedFields];
        }

        $outerField   = $innerConfig['outerField'];
        $innerEntries = [];
        $innerCounter = 0;

        foreach ($groupedBlocks as $block) {
            $sourceFields = $block['fields'] ?? [];

            [$innerFields, $innerReportedFields] = $this->_buildSingleInnerEntry(
                $innerConfig,
                $sourceFields,
                $imageReport,
                $dryRun,
            );

            $innerKey                = 'new' . (++$innerCounter);
            $innerEntries[$innerKey] = [
                'type'   => $innerConfig['innerType'],
                'fields' => $innerFields,
            ];

            // Report field names from the first item only.
            if ($innerCounter === 1) {
                $reportedFields = array_merge($reportedFields, $innerReportedFields);
            }
        }

        $innerMatrixData = [$outerField => $innerEntries];

        return [$outerFields, $innerMatrixData, $reportedFields, []];
    }

    /**
     * Builds the outer fields and inner Matrix data for a single block.
     *
     * Returns a tuple of [outerFields, innerMatrixData, reportedFields, cardRefs, nestedButtonsMeta].
     * cardRefs is non-empty only for cards blocks in pages/children modes.
     * nestedButtonsMeta is non-default only for the Text block's text_columns
     * branch — see docs/block-mapping.md "Text blocks — nested action buttons".
     *
     * @param string $blockType     ContentIQ block type ('cards', 'text', etc).
     * @param array  $mapping       Block mapping definition from defaults.php.
     * @param array  $sourceFields  ContentIQ fields for this block.
     * @param array  &$imageReport  Image report array, mutated by image handlers.
     * @param bool   $dryRun
     * @param string $hostPageSlug  The slug of the page being imported (for children mode).
     * @return array{0: array, 1: array, 2: string[], 3: array, 4: array{pending: array, noteCount: int}}
     *         [outerFields, innerMatrixData, reportedFields, cardRefs, nestedButtonsMeta]
     */
    private function _buildBlock(
        string $blockType,
        array $mapping,
        array $sourceFields,
        array &$imageReport,
        bool $dryRun,
        string $hostPageSlug,
    ): array {
        $outerFields       = [];
        $reportedFields    = [];
        $cardRefs          = [];  // Deferred refs for pages/children modes
        $nestedButtonsMeta = ['pending' => [], 'noteCount' => 0];  // Text block only — see text_columns branch below

        // Resolve outer fields (e.g. layout dropdown on the outer entry type).
        foreach ($mapping['outerFields'] ?? [] as $contentiqKey => [$craftHandle, $handlerType]) {
            // '_block' is a special key meaning "pass the entire source fields to the handler".
            $value   = $contentiqKey === '_block' ? $sourceFields : ($sourceFields[$contentiqKey] ?? null);
            $resolved = $this->_resolveFieldByHandler($handlerType, $craftHandle, $value, $imageReport, $dryRun);

            foreach ($resolved as $handle => $fieldValue) {
                // Internal keys (prefixed _) are injected into sourceFields for
                // inner matrix resolution — they are not Craft field values.
                if (str_starts_with($handle, '_')) {
                    $sourceFields[$handle] = $fieldValue;
                    continue;
                }
                $outerFields[$handle] = $fieldValue;
                $reportedFields[]     = $handle;
            }
        }

        // Special handling for cards block mode branching (pages/children modes).
        // For these modes, return deferred card refs and skip inner matrix building.
        if ($blockType === 'cards') {
            $cardMode = $sourceFields['mode'] ?? 'detected';
            if ($cardMode === 'pages' || $cardMode === 'children') {
                [$cardOuterFields, $cardRefs] = $this->_buildCardsByMode(
                    $cardMode,
                    $sourceFields,
                    $outerFields,
                    $reportedFields,
                    $imageReport,
                    $dryRun,
                    $hostPageSlug,
                );
                // Merge card mode fields into outerFields
                foreach ($cardOuterFields as $handle => $value) {
                    if (!isset($outerFields[$handle])) {
                        $outerFields[$handle] = $value;
                        $reportedFields[] = $handle;
                    }
                }
                // Return without inner matrix — deferred refs travel in memory via $cardRefs
                return [$outerFields, [], $reportedFields, $cardRefs, $nestedButtonsMeta];
            }
            // Detected mode, default: inline cards become standalone entries in
            // the Cards section, related from the block's `entries` field.
            if ($this->_pageId > 0 && $this->_blockId !== null && $this->standaloneCardsActive()) {
                return $this->_buildStandaloneDetectedCards($mapping, $sourceFields, $outerFields, $reportedFields, $imageReport, $dryRun, $nestedButtonsMeta);
            }

            // Legacy fallback (no Cards section / no page id): set
            // cardsInThisBlock='manual' and continue to the inner card matrix.
            if ($this->_pageId <= 0 && $this->getStandaloneCardsConfig() !== null) {
                $this->_warnOnce('Cards: the page has no ContentIQ document id, so inline cards were written as nested manual cards instead of standalone entries.');
            }
            $this->_setModeField($outerFields, $reportedFields, 'cardsInThisBlock', 'manual');
            $this->_setModeField($outerFields, $reportedFields, 'useChildPages', false);
        }

        // Build inner Matrix data.
        $innerConfig = $mapping['innerMatrix'] ?? null;

        if ($innerConfig === null) {
            return [$outerFields, [], $reportedFields, [], $nestedButtonsMeta];  // Empty cardRefs for non-card blocks
        }

        $outerField    = $innerConfig['outerField'];
        $mode          = $innerConfig['mode'] ?? 'single';
        $innerEntries  = [];

        if ($mode === 'single') {
            [$innerFields, $innerReportedFields] = $this->_buildSingleInnerEntry(
                $innerConfig,
                $sourceFields,
                $imageReport,
                $dryRun,
            );

            $innerEntries['new1'] = [
                'type'   => $innerConfig['innerType'],
                'fields' => $innerFields,
            ];

            $reportedFields = array_merge($reportedFields, $innerReportedFields);
        } elseif ($mode === 'text_columns') {
            $columns = $sourceFields['columns'] ?? 'singleColumn';
            $nodes   = $sourceFields['nodes'] ?? [];

            // Split the nodes into columns: everything up to and including the
            // first heading is the left column, whatever follows is the right
            // one. singleColumn (or twoColumns with no heading) stays as one.
            $columnNodes = [$nodes];

            if ($columns === 'twoColumns') {
                $headingIndex = -1;
                foreach ($nodes as $i => $node) {
                    if (($node['type'] ?? '') === 'heading') {
                        $headingIndex = $i;
                        break;
                    }
                }

                if ($headingIndex !== -1) {
                    $secondNodes = array_values(array_slice($nodes, $headingIndex + 1));
                    $columnNodes = [array_values(array_slice($nodes, 0, $headingIndex + 1))];

                    if (!empty($secondNodes)) {
                        $columnNodes[] = $secondNodes;
                    }
                }
            }

            // Current Starter layout: the first column lives on the outer entry's
            // own Rich Text field and the inner Matrix holds at most one further
            // column. Sites predating that change have no such field on the outer
            // entry type, and writing to it would lose the column silently —
            // Craft's Matrix save path swallows unknown nested handles
            // (Matrix::_createEntriesFromSerializedData() catches
            // InvalidFieldException) — so probe the layout before relying on it.
            $firstColumnField = $innerConfig['firstColumnField'] ?? null;
            $nodesMapping     = $innerConfig['fields']['nodes'] ?? null;
            $liftFirstColumn  = $firstColumnField !== null
                && $nodesMapping !== null
                && $this->_entryTypeHasField($mapping['outerType'], $firstColumnField);

            if ($firstColumnField !== null && !$liftFirstColumn) {
                $this->_warnOnce(sprintf(
                    "Text blocks: '%s' has no '%s' field, so every column was written to the '%s' Matrix (pre-split layout). Pull the current Craft Starter's Text block config to get the new layout.",
                    $mapping['outerType'],
                    $firstColumnField,
                    $outerField,
                ));
            }

            // Text blocks' CTA buttons become CKEditor nested `actionButtons`
            // entries instead of inline <a> tags — see docs/block-mapping.md
            // "Text blocks — nested action buttons" and ImportService::
            // _writeNestedActionButtons(). Scoped to the Text block (the only
            // text_columns user) via $blockType, gated on the config flag,
            // and never written on a dry run — ImportService needs a real
            // saved owner/inner block element before it can create the
            // nested Craft entries the CKEditor purifier requires (no
            // placeholder id survives the save — see docs/block-mapping.md).
            // A dry run still counts what WOULD become nested rows, purely
            // for the block report note below.
            $nestedButtonsConfig  = $blockType === 'text' ? ($this->_mapping['textBlockNestedButtons'] ?? []) : [];
            $nestedButtonsEnabled = !empty($nestedButtonsConfig['enabled']);
            $nestedButtonsWrite   = $nestedButtonsEnabled && !$dryRun;
            $nestedButtonsPending = [];
            $nestedButtonsNotes   = 0;

            if ($liftFirstColumn) {
                $firstColumnNodes = array_shift($columnNodes);
                $resolved         = $this->_resolveFieldByHandler(
                    $nodesMapping[1],
                    $firstColumnField,
                    $firstColumnNodes,
                    $imageReport,
                    $dryRun,
                );

                if ($nestedButtonsEnabled) {
                    $segments    = ContentIQImporter::$plugin->nodes->renderSegmented($firstColumnNodes);
                    $buttonCount = $this->_countSegmentButtons($segments);

                    if ($nestedButtonsWrite) {
                        // Overrides the <a>-rendered value _resolveFieldByHandler()
                        // just produced — html-only concatenation is byte-identical
                        // to it for prose (see NodesRenderer::renderSegmented()),
                        // minus the button run(s), which become nested entries below.
                        $resolved[$firstColumnField] = $this->_htmlOnlyFromSegments($segments);

                        if ($buttonCount > 0) {
                            $nestedButtonsPending['richText'] = $segments;
                        }
                    } elseif ($buttonCount > 0) {
                        // Dry run — keep today's <a>-rendered value; only the count differs.
                        $nestedButtonsNotes += $buttonCount;
                    }
                }

                foreach ($resolved as $handle => $fieldValue) {
                    $outerFields[$handle] = $fieldValue;
                    $reportedFields[]     = $handle;
                }
            }

            // Whatever's left becomes inner entries. An empty list is meaningful:
            // it clears any inner blocks a previous import left behind.
            $innerCounter = 0;

            foreach ($columnNodes as $columnSlice) {
                [$innerFields, $innerReportedFields] = $this->_buildSingleInnerEntry(
                    $innerConfig,
                    array_merge($sourceFields, ['nodes' => $columnSlice]),
                    $imageReport,
                    $dryRun,
                );

                $innerKey = 'new' . (++$innerCounter);

                if ($nestedButtonsEnabled && $nodesMapping !== null) {
                    $segments    = ContentIQImporter::$plugin->nodes->renderSegmented($columnSlice);
                    $buttonCount = $this->_countSegmentButtons($segments);

                    if ($nestedButtonsWrite) {
                        $innerFields[$nodesMapping[0]] = $this->_htmlOnlyFromSegments($segments);

                        if ($buttonCount > 0) {
                            $nestedButtonsPending['textBlocks'][$innerKey] = $segments;
                        }
                    } elseif ($buttonCount > 0) {
                        $nestedButtonsNotes += $buttonCount;
                    }
                }

                $innerEntries[$innerKey] = [
                    'type'   => $innerConfig['innerType'],
                    'fields' => $innerFields,
                ];

                if ($innerCounter === 1) {
                    $reportedFields = array_merge($reportedFields, $innerReportedFields);
                }
            }

            $nestedButtonsMeta = ['pending' => $nestedButtonsPending, 'noteCount' => $nestedButtonsNotes];
        } else {
            $sourceKey   = $innerConfig['sourceKey'] ?? '';
            $items       = $sourceFields[$sourceKey] ?? [];

            // Fallback source key — used when primary is empty. FAQ items now
            // come from _faqItems (merged from fields.nodes' faq_items nodes via
            // faqNodes); the flat fields.items array is legacy — present only on
            // exports from older ContentIQ instances.
            if (empty($items) && isset($innerConfig['fallbackSourceKey'])) {
                $items = $sourceFields[$innerConfig['fallbackSourceKey']] ?? [];
            }
            $innerCounter = 0;

            foreach ($items as $item) {
                [$innerFields, $innerReportedFields] = $this->_buildSingleInnerEntry(
                    $innerConfig,
                    is_array($item) ? $item : [],
                    $imageReport,
                    $dryRun,
                );

                $innerKey                  = 'new' . (++$innerCounter);
                $innerEntries[$innerKey]   = [
                    'type'   => $innerConfig['innerType'],
                    'fields' => $innerFields,
                ];

                // Only report field names from the first item — they're all the same.
                if ($innerCounter === 1) {
                    $reportedFields = array_merge($reportedFields, $innerReportedFields);
                }
            }
        }

        $innerMatrixData = [$outerField => $innerEntries];

        return [$outerFields, $innerMatrixData, $reportedFields, [], $nestedButtonsMeta];
    }

    /**
     * Concatenates only the 'html' segments from {@see NodesRenderer::renderSegmented()}'s
     * output, dropping any 'buttons' segments — used to write a Text block's
     * richText value once its CTA buttons are being lifted into CKEditor
     * nested entries instead of inline <a> tags (textBlockNestedButtons).
     *
     * @param array $segments Ordered segment list from renderSegmented().
     * @return string
     */
    private function _htmlOnlyFromSegments(array $segments): string
    {
        $html = '';

        foreach ($segments as $segment) {
            if (isset($segment['html'])) {
                $html .= $segment['html'];
            }
        }

        return $html;
    }

    /**
     * Counts every button across every 'buttons' segment in a
     * {@see NodesRenderer::renderSegmented()} result.
     *
     * @param array $segments Ordered segment list from renderSegmented().
     * @return int
     */
    private function _countSegmentButtons(array $segments): int
    {
        $count = 0;

        foreach ($segments as $segment) {
            if (isset($segment['buttons'])) {
                $count += count($segment['buttons']);
            }
        }

        return $count;
    }

    /**
     * Builds an actionButtons Matrix field value from a flat button array
     * ({label, url, target}) — the shape {@see NodesRenderer::renderSegmented()}
     * returns for a 'buttons' segment. Public wrapper around
     * {@see _buildActionButtonsMatrix()} so ImportService::
     * _writeNestedActionButtons() (CKEditor nested action-button entries —
     * see docs/block-mapping.md "Text blocks — nested action buttons") builds
     * the exact same shape, through the exact same LinkHelper::hyperUrlLink()
     * construction, as every other button mapping in this class, rather than
     * re-deriving it.
     *
     * @param array<int, array{label: string, url: string, target: mixed}> $buttons
     * @return array<string, array> Matrix data keyed by 'new1', 'new2', …
     */
    public function buildActionButtonsMatrixFromSegment(array $buttons): array
    {
        $nodes = array_map(
            static fn(array $button): array => [
                'type'   => 'ctaButton',
                'label'  => $button['label'] ?? '',
                'url'    => $button['url'] ?? '',
                'target' => $button['target'] ?? null,
                'asset'  => $button['asset'] ?? null,
            ],
            $buttons,
        );

        return $this->_buildActionButtonsMatrix($nodes);
    }

    /**
     * Resolves a single inner entry's fields from a source fields array.
     *
     * Used for both 'single' mode (resolves from the block's top-level fields)
     * and 'repeated' mode (resolves from each item in the source array).
     *
     * @param array  $innerConfig  The innerMatrix config.
     * @param array  $sourceFields The source data (block fields or item from repeated array).
     * @param array  &$imageReport
     * @param bool   $dryRun
     * @return array{0: array<string, mixed>, 1: string[]}
     */
    private function _buildSingleInnerEntry(
        array $innerConfig,
        array $sourceFields,
        array &$imageReport,
        bool $dryRun,
    ): array {
        $innerFields    = [];
        $reportedFields = [];

        foreach ($innerConfig['fields'] as $contentiqKey => [$craftHandle, $handlerType]) {
            // '_block' passes the entire source fields to the handler (e.g. when the
            // output is derived from multiple keys, like mediaType + image routing).
            $value    = $contentiqKey === '_block' ? $sourceFields : ($sourceFields[$contentiqKey] ?? null);
            $resolved = $this->_resolveFieldByHandler($handlerType, $craftHandle, $value, $imageReport, $dryRun);

            foreach ($resolved as $handle => $fieldValue) {
                $innerFields[$handle] = $fieldValue;
                $reportedFields[]     = $handle;
            }
        }

        return [$innerFields, $reportedFields];
    }

    /**
     * Resolves a single field value using the specified handler type.
     *
     * Returns an associative array keyed by Craft field handle(s).
     *
     * @param string     $handlerType  Handler type string from the block mapping.
     * @param string     $craftHandle  Destination Craft field handle.
     * @param mixed      $value        Raw value from the ContentIQ source data.
     * @param array      &$imageReport Image report array, mutated by image handlers.
     * @param bool       $dryRun
     * @return array<string, mixed>
     */
    private function _resolveFieldByHandler(
        string $handlerType,
        string $craftHandle,
        mixed $value,
        array &$imageReport,
        bool $dryRun,
    ): array {
        return match ($handlerType) {
            'nodes'                  => $this->_handleNodes($craftHandle, $value),
            'mediaNodes'             => $this->_handleMediaNodes($craftHandle, $value),
            'textMediaMedia'         => $this->_handleTextMediaMedia($value, $imageReport, $dryRun),
            'image'                  => $this->_handleImage($craftHandle, $value, $imageReport, $dryRun),
            'images'                 => $this->_handleImages($craftHandle, $value, $imageReport, $dryRun),
            'heading'                => $this->_handleHeading($craftHandle, $value),
            'body'                   => $this->_handleBody($craftHandle, $value),
            'layout'                 => $this->_handlePassThrough($craftHandle, $value),
            'textMediaLayout'        => $this->_handleTextMediaLayout($craftHandle, $value),
            'tableHtml'              => $this->_handleTableHtml($craftHandle, $value),
            'hyperButton'            => $this->_handleHyperButton($craftHandle, $value),
            'buttonLabel'            => $this->_handleButtonLabel($craftHandle, $value),
            'cardButtonLink'         => $this->_handleCardButtonLink($craftHandle, $value),
            'cardTitle'              => [$craftHandle => CardTitle::plainText($value)],
            'cardLink'               => $this->_handleStandaloneCardLink($craftHandle, $value),
            'cardButtons'            => $this->_handleStandaloneCardButtons($craftHandle, $value),
            'faqNodes'               => $this->_handleFaqNodes($craftHandle, $value),
            'buttonNodes'            => $this->_handleButtonNodes($craftHandle, $value),
            'uspContent'             => $this->_handleUspContent($craftHandle, $value),
            'collectionSection'      => $this->_handleCollectionSection($craftHandle, $value),
            'collectionListingNodes' => $this->_handleCollectionListingNodes($craftHandle, $value),
            'galleryNodes'           => $this->_handleGalleryNodes($craftHandle, $value),
            'gallerySource'          => $this->_handleGallerySource($craftHandle, $value),
            'assetFolder'            => $this->_handleAssetFolder($craftHandle, $value, $dryRun),
            default                  => $this->_handlePassThrough($craftHandle, $value),
        };
    }

    /**
     * Renders a ContentIQ nodes array to an HTML string.
     *
     * @param string $handle
     * @param mixed  $value
     * @return array<string, string>
     */
    private function _handleNodes(string $handle, mixed $value): array
    {
        $html = ContentIQImporter::$plugin->nodes->render(is_array($value) ? $value : []);

        return [$handle => $html];
    }

    /**
     * Renders a nodes array to richText while lifting ctaButton nodes into an actionButtons Matrix.
     *
     * Used by blocks (e.g. text_and_media) whose entry type has both a richText
     * field and an actionButtons Matrix. ctaButton nodes are removed from the
     * rendered HTML and emitted as managed Action Button entries instead of raw
     * <a> tags — matching the behaviour of the faq and price_list blocks.
     *
     * @param string $handle The richText field handle.
     * @param mixed  $value  ContentNode[] that may contain ctaButton nodes.
     * @return array<string, mixed>
     */
    private function _handleMediaNodes(string $handle, mixed $value): array
    {
        if (!is_array($value)) {
            $value = [];
        }

        $contentNodes = array_values(array_filter(
            $value,
            static fn($node) => ($node['type'] ?? '') !== 'ctaButton',
        ));

        $result = [$handle => ContentIQImporter::$plugin->nodes->render($contentNodes)];

        $actionButtons = $this->_buildActionButtonsMatrix($value);
        if (!empty($actionButtons)) {
            $result['actionButtons'] = $actionButtons;
        }

        return $result;
    }

    /**
     * Resolves the mediaType and media fields for a text_and_media inner block.
     *
     * The block's `media_type` selects the Craft media treatment (whitelisted:
     * image | backgroundImage | video). When `media_type` is absent (a
     * ContentIQ release predating it) the legacy `layout === 'background'`
     * maps to backgroundImage, anything else to image. ContentIQ also still
     * emits `layout: 'background'` as a legacy shadow when media_type is
     * backgroundImage; {@see _handleTextMediaLayout()} maps it to the default.
     *   - image → the image is set on the image field (left/right position
     *     comes from the outer entry's blockLayout).
     *   - backgroundImage → routed to the desktop/mobile background image
     *     fields the template reads. `image` is the desktop background; the
     *     optional `mobile_image` is the mobile background, falling back to
     *     the desktop image when not supplied.
     *   - video → mediaType 'video' plus a `videoBlock` ContentBlock value;
     *     see {@see _buildTextMediaVideo()}.
     *
     * Receives the entire inner block fields array (via the '_block' source key).
     *
     * @param mixed $value        The inner block fields array ({nodes, image, mobile_image, layout, media_type, video}).
     * @param array &$imageReport Image report array, mutated by the image handler.
     * @param bool  $dryRun
     * @return array<string, mixed>
     */
    private function _handleTextMediaMedia(mixed $value, array &$imageReport, bool $dryRun): array
    {
        $fields    = is_array($value) ? $value : [];
        $image     = $fields['image'] ?? null;
        $mediaType = $fields['media_type'] ?? null;

        if (!in_array($mediaType, ['image', 'backgroundImage', 'video'], true)) {
            $mediaType = (string)($fields['layout'] ?? '') === 'background' ? 'backgroundImage' : 'image';
        }

        if ($mediaType === 'video') {
            return $this->_buildTextMediaVideo($fields['video'] ?? null, $imageReport, $dryRun);
        }

        if ($mediaType === 'backgroundImage') {
            $desktopIds = $this->_handleImage('desktopBackgroundImage', $image, $imageReport, $dryRun)['desktopBackgroundImage'];

            // Optional mobile background — fall back to the desktop image when absent
            // so mobile doesn't drop to the global placeholder.
            $mobileImage = $fields['mobile_image'] ?? null;
            $mobileIds   = is_array($mobileImage) && !empty($mobileImage['url'])
                ? $this->_handleImage('mobileBackgroundImage', $mobileImage, $imageReport, $dryRun)['mobileBackgroundImage']
                : $desktopIds;

            return [
                'mediaType'              => 'backgroundImage',
                'desktopBackgroundImage' => $desktopIds,
                'mobileBackgroundImage'  => $mobileIds,
            ];
        }

        return ['mediaType' => 'image'] + $this->_handleImage('image', $image, $imageReport, $dryRun);
    }

    /**
     * Builds the mediaType + `videoBlock` values for a Text & Media video block.
     *
     * Wire shape: `video` = `{source: 'asset'|'streaming', asset: {key,url,mime,filename}|null, url: string|null}`.
     *   - streaming → `videoBlock = {fields: {videoSource: 'streaming', videoUrl: <url>}}`
     *     (OembedField accepts a plain URL string).
     *   - asset → `videoBlock = {fields: {videoSource: 'asset', videoAsset: [assetId]}}`,
     *     the file imported via ImageImportService into the page's images
     *     folder (like images; the larger `maxVideoBytes` cap applies).
     *
     * Wire `video.poster` (an image object; empty shape = none) is written to
     * `alternativePosterImage` as `[assetId]` for either source, via the normal
     * image import path. `playVideo` is a CMS-editor choice and never written.
     * The values are wrapped in `['fields' => …]` because Craft's ContentBlock
     * field only reads that key from serialized data (hero precedent).
     *
     * Missing target handles are non-fatal (hero precedent):
     * a page-report warning is raised and the block falls back to an image
     * block with no image. An empty video (no URL / no asset) still sets
     * mediaType 'video' with a warning; a failed asset import does too.
     *
     * @param mixed $video        The wire `video` object.
     * @param array &$imageReport Image report array, mutated by the image handler.
     * @param bool  $dryRun
     * @return array<string, mixed>
     */
    private function _buildTextMediaVideo(mixed $video, array &$imageReport, bool $dryRun): array
    {
        $innerType = 'textAndMediaBlock';
        $block     = 'videoBlock';
        $video     = is_array($video) ? $video : [];
        $source    = ($video['source'] ?? null) === 'asset' ? 'asset' : 'streaming';

        $fallback = ['mediaType' => 'image'];

        if (!$this->_entryTypeHasField($innerType, $block)) {
            $this->_warnOnce("Text & Media video: the {$innerType} entry type has no '{$block}' field, so video blocks were imported as empty image blocks. Update the starter or map the video manually.");

            return $fallback;
        }

        $hasNested = fn(string $handle): bool => $this->_entryTypeHasField("{$innerType}:{$block}", $handle);

        $videoValues = [];

        if ($source === 'streaming') {
            $url = trim((string)($video['url'] ?? ''));

            if (!$hasNested('videoSource')) {
                $this->_warnOnce("Text & Media video: the {$block} field has no 'videoSource' field; the streaming URL was written without selecting a source (the starter default is streaming).");
            } else {
                $videoValues['videoSource'] = 'streaming';
            }

            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                $this->_warnings[] = $url === ''
                    ? 'Text & Media video block has no streaming URL — the video was left empty.'
                    : "Text & Media video URL \"{$url}\" is not an http(s) URL — the video was left empty.";
            } elseif (!$hasNested('videoUrl')) {
                $this->_warnOnce("Text & Media video: the {$block} field has no 'videoUrl' field; streaming URLs were skipped.");
            } else {
                $videoValues['videoUrl'] = $url;
            }
        } else {
            if (!$hasNested('videoSource') || !$hasNested('videoAsset')) {
                $this->_warnOnce("Text & Media video: the {$block} field is missing 'videoSource' or 'videoAsset'; uploaded video files were skipped and the block was imported as an empty image block.");

                return $fallback;
            }

            $videoValues['videoSource'] = 'asset';
            $asset                      = $video['asset'] ?? null;

            if (!is_array($asset) || empty($asset['url'])) {
                $this->_warnings[] = 'Text & Media video block has no video file — the video was left empty.';
            } else {
                $ids = $this->_handleImage('videoAsset', $asset, $imageReport, $dryRun, false)['videoAsset'];

                if ($ids === [] && !$dryRun) {
                    $name = (string)($asset['filename'] ?? $asset['key'] ?? $asset['url']);
                    $this->_warnings[] = "Text & Media video file \"{$name}\" could not be imported (download failed, over the maxVideoBytes limit, or the volume rejected the file type) — the video was left empty.";
                }

                $videoValues['videoAsset'] = $ids;
            }
        }

        // Optional poster (either source): empty-shape image object = no poster.
        $poster = $video['poster'] ?? null;

        if (is_array($poster) && !empty($poster['url'])) {
            if (!$hasNested('alternativePosterImage')) {
                $this->_warnOnce("Text & Media video: the {$block} field has no 'alternativePosterImage' field; video poster images were skipped.");
            } else {
                $posterIds = $this->_handleImage('alternativePosterImage', $poster, $imageReport, $dryRun, false)['alternativePosterImage'];

                if ($posterIds === [] && !$dryRun) {
                    $this->_warnings[] = 'Text & Media video poster image could not be imported — the video was left without a poster.';
                }

                $videoValues['alternativePosterImage'] = $posterIds;
            }
        }

        // ContentBlock::_createContentBlockFromSerializedData() only reads $value['fields'].
        return ['mediaType' => 'video', $block => ['fields' => $videoValues]];
    }

    /**
     * Builds CKEditor HTML from a USP block's fields.
     *
     * The ContentIQ USP block sends content as two separate keys:
     *   heading → {level: int, text: string} → <hN>text</hN>
     *   items   → string[]                  → <ul><li>…</li></ul>
     *
     * Falls back to rendering a 'nodes' array if present (legacy / future format).
     *
     * @param string $handle
     * @param mixed  $value  Entire block fields array (passed via '_block' contentiqKey).
     * @return array<string, string>
     */
    private function _handleUspContent(string $handle, mixed $value): array
    {
        if (!is_array($value)) {
            return [$handle => ''];
        }

        // Fallback: if a 'nodes' array is present, render it via NodesRenderer.
        if (!empty($value['nodes']) && is_array($value['nodes'])) {
            $html = ContentIQImporter::$plugin->nodes->render($value['nodes']);
            return [$handle => $html];
        }

        $html = '';

        // heading — {level, text}
        $heading = $value['heading'] ?? null;
        if (is_array($heading) && isset($heading['text']) && (string)$heading['text'] !== '') {
            $level = max(1, min(6, (int)($heading['level'] ?? 2)));
            $text  = htmlspecialchars((string)$heading['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html .= "<h{$level}>{$text}</h{$level}>";
        }

        // items — flat string array → <ul>
        $items = $value['items'] ?? [];
        if (!empty($items) && is_array($items)) {
            $lis = '';
            foreach ($items as $item) {
                $text  = htmlspecialchars((string)$item, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $lis  .= "<li>{$text}</li>";
            }
            $html .= "<ul>{$lis}</ul>";
        }

        return [$handle => $html];
    }

    /**
     * Resolves a ContentIQ collection slug to a Craft section handle.
     *
     * The wire value is a collection slug from the same vocabulary as
     * `document.content_type` (e.g. `case_studies`). It is resolved to the
     * Craft section handle through the content_types routing map. An unmapped
     * slug is stored raw and raises a user-facing warning (mirroring the
     * treatment of unmapped content types).
     *
     * @param string $handle Destination Craft field handle (e.g. 'listingSection').
     * @param mixed  $value  ContentIQ collection slug string.
     * @return array<string, string>
     */
    private function _handleCollectionSection(string $handle, mixed $value): array
    {
        $slug = is_string($value) ? trim($value) : '';

        if ($slug === '') {
            return [$handle => ''];
        }

        $section = ContentIQImporter::$plugin->imports->getContentTypesMap()[$slug]['section'] ?? null;

        if ($section === null) {
            Craft::warning("ContentIQ collection_listing references unknown collection '{$slug}' — storing raw slug.", __METHOD__);
            $this->_warnings[] = "Collection Listing references unknown collection '{$slug}' — stored the raw slug; map it under ContentiQ → Mappings (or add a content_types override in config/contentiq.php).";

            return [$handle => $slug];
        }

        return [$handle => $section];
    }

    /**
     * Renders Collection Listing intro nodes, dropping bracketed listing
     * placeholders first.
     *
     * ContentiQ authors mark where the listing sits with a paragraph like
     * "[Blog Listing]", "[Team Listing]" or "[Listing Grid]". The rendered
     * listing takes that space in Craft, so any paragraph whose entire text is
     * square-bracketed and contains the word "listing" or "grid" is dropped
     * before the remaining nodes render to HTML.
     *
     * @param string $handle
     * @param mixed  $value
     * @return array<string, string>
     */
    private function _handleCollectionListingNodes(string $handle, mixed $value): array
    {
        $nodes = is_array($value) ? $value : [];

        $nodes = array_values(array_filter($nodes, function (mixed $node): bool {
            if (!is_array($node) || ($node['type'] ?? '') !== 'paragraph') {
                return true;
            }

            $text = is_scalar($node['text'] ?? null) ? trim((string)$node['text']) : '';

            return !preg_match('/^\[[^\[\]]*\b(listings?|grids?)\b[^\[\]]*\]$/i', $text);
        }));

        return [$handle => ContentIQImporter::$plugin->nodes->render($nodes)];
    }

    /**
     * Renders Image Gallery richText nodes, dropping bracketed gallery
     * placeholders first.
     *
     * The mirror of _handleCollectionListingNodes(), for the same reason and
     * with the same deliberately narrow shape. ContentiQ authors mark where
     * the gallery sits with a paragraph like "[Image gallery]" or
     * "[Gallery]"; the rendered gallery takes that space in Craft, so the
     * placeholder would otherwise sit as literal text directly above the real
     * images. Any paragraph whose entire text is square-bracketed and
     * contains the word "gallery" (or "galleries") is dropped before the
     * remaining nodes render to HTML.
     *
     * Vocabulary-limited and scoped to this ONE block on purpose. Bracketed
     * text is content everywhere else — including a "[Image gallery]" an
     * author typed inside a Custom block, which is not this handler and is
     * written through verbatim. See docs/block-mapping.md.
     *
     * @param string $handle
     * @param mixed  $value
     * @return array<string, string>
     */
    private function _handleGalleryNodes(string $handle, mixed $value): array
    {
        $nodes = is_array($value) ? $value : [];

        $nodes = array_values(array_filter($nodes, function (mixed $node): bool {
            if (!is_array($node) || ($node['type'] ?? '') !== 'paragraph') {
                return true;
            }

            $text = is_scalar($node['text'] ?? null) ? trim((string)$node['text']) : '';

            return !preg_match('/^\[[^\[\]]*\b(galler(?:y|ies))\b[^\[\]]*\]$/i', $text);
        }));

        // ctaButton nodes are lifted into the block's actionButtons Matrix
        // (mirrors _handleMediaNodes()) instead of rendering as inline <a>
        // tags; imageGallery.twig loops actionButtons. A button written
        // mid-flow therefore moves to the bottom of the block. When there are
        // none, emit [] so a re-sync clears buttons a previous sync wrote.
        //
        // A layout WITHOUT actionButtons keeps the pre-1.41 behaviour: Craft's
        // Matrix save swallows unknown nested handles, so lifting the buttons
        // would silently lose ones that render today. Render them inline and
        // warn once instead.
        if (!$this->_entryTypeHasField('imageGallery', 'actionButtons')) {
            foreach ($nodes as $node) {
                if (is_array($node) && ($node['type'] ?? '') === 'ctaButton') {
                    $this->_warnOnce("Image Gallery: 'imageGallery' has no 'actionButtons' field — buttons stay inline in the rich text. Pull the current Craft starter to render them as buttons.");
                    break;
                }
            }

            return [$handle => ContentIQImporter::$plugin->nodes->render($nodes)];
        }

        $contentNodes = array_values(array_filter(
            $nodes,
            static fn($node) => !is_array($node) || ($node['type'] ?? '') !== 'ctaButton',
        ));

        $result        = [$handle => ContentIQImporter::$plugin->nodes->render($contentNodes)];
        $actionButtons = $this->_buildActionButtonsMatrix($nodes);
        $result['actionButtons'] = $actionButtons;

        return $result;
    }

    /**
     * Maps ContentIQ's neutral Image Gallery `source` vocabulary
     * (`'images'` | `'folder'`) to Craft's `imageSource` dropdown values
     * (`'images'` | `'folders'` — note Craft's is plural for the folder
     * option). Anything else (missing key, unrecognised value) defaults to
     * `'images'`, matching the dropdown's own default and Phase 1's
     * always-`'images'` wire contract.
     *
     * @param string $handle Destination Craft field handle ('imageSource').
     * @param mixed  $value  ContentIQ 'source' wire value.
     * @return array<string, string>
     */
    private function _handleGallerySource(string $handle, mixed $value): array
    {
        return [$handle => $value === 'folder' ? 'folders' : 'images'];
    }

    /**
     * Resolves an Image Gallery's "Choose Folder" `folder` wire value (a raw
     * ContentIQ folder name) to the UID string `AssetFolderField` expects.
     *
     * Requires `assetFolderStrategy: 'sitemap'` — under `'flat'` every page
     * shares one asset folder, so a per-page gallery folder can't be named
     * without pointing at a folder holding every OTHER page's images too.
     * Warns and leaves the field null rather than writing a wrong folder.
     *
     * `_resolveFieldByHandler()` is never given the page's own resolved
     * asset folder path, so this reads it from
     * `ImageImportService::getPreparedFolderPath()` — set once per page by
     * `ImportService::_preparePageAssetTargets()`'s `prepare()` call, which
     * always runs before `MatrixBuilder::build()` (see docs/import-pipeline.md).
     * `AssetFolderPath::withSubfolder()` appends the gallery's own folder
     * name as one more level under that page folder, matching how
     * `assets[]`/`files[]` items with their own ContentIQ `folder` are filed.
     *
     * Folder resolution mirrors every other lookup in this plugin: read-only
     * (`findFolder()`, via `ImageImportService::resolveFolderByPath()`) on a
     * dry run — including the CP Preview screen, which is also `$dryRun`
     * here — so previewing a sync never creates folder records; a real run
     * creates the folder if it doesn't exist yet. A not-yet-existing folder
     * on a dry run resolves to null WITHOUT a warning — that's the expected,
     * silent Preview shape, not a failure.
     *
     * `AssetFolderField` performs no validation of its own — a bad UID
     * normalises to null silently in Craft — so the resolved folder is
     * checked against the run's own prepared images volume before its UID
     * is trusted; anything else (unresolvable, wrong volume) warns and
     * leaves the field null.
     *
     * @param string $handle Destination Craft field handle ('assetFolder').
     * @param mixed  $value  ContentIQ 'folder' wire value — a raw folder name, or null.
     * @param bool   $dryRun
     * @return array<string, string|null>
     */
    private function _handleAssetFolder(string $handle, mixed $value, bool $dryRun): array
    {
        $folderName = is_string($value) ? trim($value) : '';

        if ($folderName === '') {
            // 'images' mode (or a malformed 'folder' value) — nothing to resolve.
            return [$handle => null];
        }

        if (!$this->_isSitemap) {
            $this->_warnings[] = "Image Gallery \"Choose Folder\" folder \"{$folderName}\" was skipped — folder mode needs assetFolderStrategy 'sitemap' in config/contentiq.php (this project uses 'flat', where every page shares one asset folder).";

            return [$handle => null];
        }

        $images         = ContentIQImporter::$plugin->images;
        $pageFolderPath = $images->getPreparedFolderPath();

        if ($pageFolderPath === null) {
            $this->_warnings[] = "Image Gallery folder \"{$folderName}\" could not be resolved — this page's asset folder was never prepared.";

            return [$handle => null];
        }

        $fullPath = AssetFolderPath::withSubfolder($pageFolderPath, $folderName);
        $folder   = $images->resolveFolderByPath($fullPath, $dryRun);

        if ($folder === null) {
            // Dry-run (including CP Preview): a not-yet-existing folder is
            // the expected, silent shape — nothing has synced yet to have
            // created it. A real run reaching here means the images volume
            // itself is unresolved (see resolveFolderByPath()).
            if (!$dryRun) {
                $this->_warnings[] = "Image Gallery folder \"{$folderName}\" could not be resolved to a Craft asset folder — check the 'assetVolume' key in config/contentiq.php.";
            }

            return [$handle => null];
        }

        $volume = $images->getPreparedVolume();

        if ($volume === null || (int)$folder->volumeId !== (int)$volume->id) {
            $this->_warnings[] = "Image Gallery folder \"{$folderName}\" resolved outside the expected asset volume — skipped.";

            return [$handle => null];
        }

        return [$handle => $folder->uid];
    }

    /**
     * Downloads (or dry-runs) an image and returns an asset ID array.
     *
     * Mutates $imageReport with a record of the image for output display.
     *
     * @param string $handle
     * @param mixed  $value
     * @param array  &$imageReport
     * @param bool   $dryRun
     * @param bool   $warn False when the caller words its own failure warning.
     * @return array<string, int[]>
     */
    private function _handleImage(string $handle, mixed $value, array &$imageReport, bool $dryRun, bool $warn = true): array
    {
        if (!is_array($value) || empty($value['url'])) {
            return [$handle => []];
        }

        $result = ContentIQImporter::$plugin->images->importFromField($value, $dryRun);

        if ($result !== null) {
            $imageReport[] = ['filename' => $result['filename'], 'reused' => $result['reused']];

            // Item-level context (a Step A self-heal drop, or a relocation
            // whose physical file wasn't found) — non-fatal, but must reach
            // the page report, not just the Craft log.
            if (!empty($result['warning'])) {
                $this->_warnings[] = $result['warning'];
            }

            return [$handle => $result['id'] !== null ? [$result['id']] : []];
        }

        if ($warn && !$dryRun) {
            $this->_warnImageFailed($value);
        }

        return [$handle => []];
    }

    /**
     * The field is written without the image, so the report must say so.
     *
     * @param array $image The wire image object.
     */
    private function _warnImageFailed(array $image): void
    {
        // Once per file, not per line of text: the page's own file list may
        // have reported it already.
        if (!ContentIQImporter::$plugin->images->claimFailureReport($image)) {
            return;
        }

        $warning = self::imageFailedWarning($image);
        Craft::warning($warning, __METHOD__);
        $this->_warnings[] = $warning;
    }

    /**
     * The report line for a field image that couldn't be imported.
     *
     * @param array $image The wire image object.
     */
    public static function imageFailedWarning(array $image): string
    {
        $label = (string)(($image['key'] ?? '') ?: ($image['filename'] ?? '') ?: $image['url']);

        return 'Could not import image "' . $label . '" — see the Craft log for details.';
    }

    /**
     * Imports an array of images (Custom block).
     *
     * Iterates the images array, imports each asset via ImageImportService,
     * and collects the IDs. Individual failures are non-fatal — a warning is
     * logged and the image is skipped so the rest of the block still imports.
     *
     * @param string $handle
     * @param mixed  $value   Array of {key, url, alt} objects
     * @param array  $imageReport
     * @param bool   $dryRun
     * @return array<string, array>
     */
    private function _handleImages(string $handle, mixed $value, array &$imageReport, bool $dryRun): array
    {
        if (!is_array($value) || empty($value)) {
            return [$handle => []];
        }

        $ids = [];

        foreach ($value as $img) {
            if (!is_array($img) || empty($img['url'])) {
                continue;
            }

            try {
                $result = ContentIQImporter::$plugin->images->importFromField($img, $dryRun);

                if ($result !== null) {
                    $imageReport[] = ['filename' => $result['filename'], 'reused' => $result['reused']];

                    // See _handleImage() — same item-level context warning.
                    if (!empty($result['warning'])) {
                        $this->_warnings[] = $result['warning'];
                    }

                    if ($result['id'] !== null) {
                        $ids[] = $result['id'];
                    }
                } elseif (!$dryRun) {
                    $this->_warnImageFailed($img);
                }
            } catch (\Throwable $e) {
                $this->_warnImageFailed($img);
                \Craft::warning('ContentIQ: failed to import custom image "' . ($img['key'] ?? '') . '": ' . $e->getMessage(), __METHOD__);
            }
        }

        return [$handle => $ids];
    }

    /**
     * Converts a ContentIQ heading value to an HTML heading string.
     *
     * Accepts either a {level, text} object or a plain string.
     * Output is wrapped in the appropriate <hN> tag for CKEditor fields.
     *
     * @param string $handle
     * @param mixed  $value
     * @return array<string, string>
     */
    private function _handleHeading(string $handle, mixed $value): array
    {
        if (is_array($value) && isset($value['text'])) {
            $level = max(2, min(6, (int)($value['level'] ?? 3)));

            if (isset($value['content']) && is_array($value['content'])) {
                $inner = ContentIQImporter::$plugin->nodes->renderInlineContent($value['content']);
            } else {
                $inner = htmlspecialchars((string)$value['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }

            return [$handle => "<h{$level}>{$inner}</h{$level}>"];
        }

        if (is_string($value) && $value !== '') {
            $text = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            return [$handle => "<h3>{$text}</h3>"];
        }

        return [$handle => ''];
    }

    /**
     * Wraps a plain string in a paragraph tag for CKEditor rich text fields.
     *
     * @param string $handle
     * @param mixed  $value
     * @return array<string, string>
     */
    private function _handleBody(string $handle, mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [$handle => ''];
        }

        $escaped = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return [$handle => "<p>{$escaped}</p>"];
    }

    /**
     * Passes a value through unchanged.
     *
     * @param string $handle
     * @param mixed  $value
     * @return array<string, mixed>
     */
    private function _handlePassThrough(string $handle, mixed $value): array
    {
        return [$handle => $value];
    }

    /**
     * Maps a ContentIQ text-and-media layout string to a Craft dropdown value.
     *
     * ContentIQ layout values and their Craft equivalents:
     *   'image_right' → 'text-left'  (text on left, image on right — Craft default)
     *   'image_left'  → 'image-left' (image on left, text on right)
     *
     * Unmapped values fall back to 'text-left'.
     *
     * @param string $handle
     * @param mixed  $value
     * @return array<string, string>
     */
    private function _handleTextMediaLayout(string $handle, mixed $value): array
    {
        $layoutMap = [
            'image_right' => 'text-left',
            'image_left'  => 'image-left',
        ];

        $craftValue = $layoutMap[(string)$value] ?? 'text-left';

        return [$handle => $craftValue];
    }

    /**
     * Converts a ContentIQ rows array to an HTML table string for CKEditor.
     *
     * Rows format: [{isHeader: bool, cells: [string, ...]}, ...]
     *
     * @param string $handle
     * @param mixed  $value
     * @return array<string, string>
     */
    private function _handleTableHtml(string $handle, mixed $value): array
    {
        if (!is_array($value) || empty($value)) {
            return [$handle => ''];
        }

        $thead = '';
        $tbody = '';

        foreach ($value as $row) {
            if (!is_array($row) || !isset($row['cells'])) {
                continue;
            }

            $cells = $row['cells'];
            $isHeader = !empty($row['isHeader']);
            $tag = $isHeader ? 'th' : 'td';

            $rowHtml = '<tr>';
            foreach ($cells as $cell) {
                $escaped = htmlspecialchars((string)$cell, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $rowHtml .= "<{$tag}>{$escaped}</{$tag}>";
            }
            $rowHtml .= '</tr>';

            if ($isHeader) {
                $thead .= $rowHtml;
            } else {
                $tbody .= $rowHtml;
            }
        }

        $html = '<figure class="table"><table>';
        if ($thead !== '') {
            $html .= "<thead>{$thead}</thead>";
        }
        if ($tbody !== '') {
            $html .= "<tbody>{$tbody}</tbody>";
        }
        $html .= '</table></figure>';

        return [$handle => $html];
    }

    /**
     * Converts a ContentIQ button object to a Hyper link field value.
     *
     * Expects {label, url}. Buttons without a URL are skipped (returns empty array).
     *
     * @param string $handle
     * @param mixed  $value
     * @return array<string, array>
     */
    private function _handleHyperButton(string $handle, mixed $value): array
    {
        if (!is_array($value)) {
            return [$handle => []];
        }

        $label  = (string)($value['label'] ?? '');
        $url    = (string)($value['url'] ?? '');
        $target = $value['target'] ?? null;
        $asset  = $value['asset'] ?? null;

        if ($label === '' && $url === '' && empty($asset)) {
            return [$handle => [], 'showLinkAsSeparateButton' => false];
        }

        return [
            $handle => [$this->_buildActionButtonLink($label, $url, $target, $asset)],
            'showLinkAsSeparateButton' => true,
        ];
    }

    /**
     * Converts a ContentIQ card button object to the card entry type's Hyper
     * link field value.
     *
     * Mirrors {@see _handleHyperButton()}, but targets the `card` entry
     * type's `cardLink` field and its `showActionButton` lightswitch instead
     * of `hyperButton`'s `showLinkAsSeparateButton` — the card entry type has
     * no `actionButtonLabel` field, so a detected card's button can only
     * round-trip through `cardLink` now. Buttons without a label AND a url
     * are skipped (returns empty array), flipping `showActionButton` off so
     * the entry doesn't render an empty button.
     *
     * @param string $handle
     * @param mixed  $value
     * @return array<string, mixed>
     */
    private function _handleCardButtonLink(string $handle, mixed $value): array
    {
        if (!is_array($value)) {
            return [$handle => [], 'showActionButton' => false];
        }

        $label  = (string)($value['label'] ?? '');
        $url    = (string)($value['url'] ?? '');
        $target = $value['target'] ?? null;
        $asset  = $value['asset'] ?? null;

        if ($label === '' && $url === '' && empty($asset)) {
            return [$handle => [], 'showActionButton' => false];
        }

        return [
            $handle => [$this->_buildActionButtonLink($label, $url, $target, $asset)],
            'showActionButton' => true,
        ];
    }

    /**
     * Converts a ContentIQ card button object to a standalone card's Hyper
     * `cardLink` value. Unlike {@see _handleCardButtonLink()} it emits no
     * `showActionButton` key — the `standaloneCard` entry type has no such
     * field. A button with neither label nor url yields `[]` (never an omitted
     * key, so a re-sync clears a previously set link).
     *
     * @param string $handle
     * @param mixed  $value  {label, url, target} or null
     * @return array<string, array>
     */
    private function _handleStandaloneCardLink(string $handle, mixed $value): array
    {
        if (!is_array($value)) {
            return [$handle => []];
        }

        $label = (string)($value['label'] ?? '');
        $url   = (string)($value['url'] ?? '');
        $asset = $value['asset'] ?? null;

        if ($label === '' && $url === '' && empty($asset)) {
            return [$handle => []];
        }

        return [$handle => [$this->_buildActionButtonLink($label, $url, $value['target'] ?? null, $asset)]];
    }

    /**
     * Writes a standalone card's full button list (ContentiQ schema 1.6.0
     * `buttons`) to its `actionButtons` Matrix.
     *
     * 2+ buttons → every button, in order, through the same actionButton entry
     * construction as the hero/CTA/T&M paths. 0 or 1 → `[]` (the single link
     * lives in `cardLink`; the empty array clears rows a previous sync wrote).
     * Only when the standalone card layout has `actionButtons`: otherwise a
     * 2+ card warns once and stays first-only via `cardLink`, and nothing is
     * emitted for the missing field. 1.5.0 payloads carry no `buttons` key,
     * so they take the `[]` path.
     *
     * @param string $handle Destination Matrix handle ('actionButtons').
     * @param mixed  $value  [{label, url, target}, …] or null
     * @return array<string, array>
     */
    private function _handleStandaloneCardButtons(string $handle, mixed $value): array
    {
        $entryType = (string)($this->getStandaloneCardsConfig()['entryType'] ?? 'standaloneCard');

        if (!$this->_entryTypeHasField($entryType, $handle)) {
            if (is_array($value) && count($value) >= 2) {
                $this->_warnOnce("Cards: '{$entryType}' has no '{$handle}' field — cards with several buttons keep only their first button.");
            }

            return [];
        }

        $nodes = [];
        foreach (is_array($value) ? $value : [] as $button) {
            if (!is_array($button)) {
                continue;
            }
            $nodes[] = [
                'type'   => 'ctaButton',
                'label'  => $button['label'] ?? '',
                'url'    => $button['url'] ?? '',
                'target' => $button['target'] ?? null,
                'asset'  => $button['asset'] ?? null,
            ];
        }

        $matrix = $this->_buildActionButtonsMatrix($nodes);

        return [$handle => count($matrix) >= 2 ? $matrix : []];
    }

    /**
     * Extracts the label from a {label, url} button object and renders it as CKEditor HTML.
     *
     * @param string $handle
     * @param mixed  $value  {label: string, url: string} or null
     * @return array<string, string>
     */
    private function _handleButtonLabel(string $handle, mixed $value): array
    {
        if (!is_array($value) || empty($value['label'])) {
            return [$handle => ''];
        }

        return [$handle => (string)$value['label']];
    }

    /**
     * Splits a FAQ nodes array into richText (before), accordion items, and extraRichText (after).
     *
     * The nodes array may contain headings, paragraphs, and one or more faq_items
     * nodes — ContentIQ emits one faq_items node per run of consecutive accordion
     * items, so content interleaved between two runs of accordion items (e.g. a
     * paragraph splitting one FAQ list into two) produces two separate faq_items
     * nodes rather than one.
     *
     * Content before the FIRST faq_items node → richText (rendered as HTML).
     * Every faq_items node's items are merged, in document order, into a single
     * accordion list — returned under the _faqItems key for the caller to handle.
     * Everything from the first faq_items node onwards that isn't itself a
     * faq_items node (including any content sitting between two runs) →
     * extraRichText (rendered as HTML). This is the least-surprising rule: once
     * the accordion starts, only accordion items are pulled out of the flow —
     * surrounding prose stays together in extraRichText rather than being
     * scattered back in between accordion runs.
     * ctaButton nodes are skipped throughout.
     *
     * @param string $handle Ignored — this handler returns multiple fixed handles.
     * @param mixed  $value  The nodes array from the ContentIQ FAQ block.
     * @return array<string, mixed>
     */
    private function _handleFaqNodes(string $handle, mixed $value): array
    {
        if (!is_array($value) || empty($value)) {
            return ['richText' => '', 'extraRichText' => '', '_faqItems' => []];
        }

        $beforeNodes    = [];
        $afterNodes     = [];
        $faqItems       = [];
        $foundFaqItems  = false;

        foreach ($value as $node) {
            $type = $node['type'] ?? '';

            if ($type === 'faq_items') {
                // Merge in document order — a run's items are appended to any
                // already collected from an earlier faq_items node, rather than
                // replacing them.
                $faqItems      = array_merge($faqItems, $node['faqItems'] ?? []);
                $foundFaqItems = true;
                continue;
            }

            // ctaButton nodes are lifted into the actionButtons Matrix below.
            if ($type === 'ctaButton') {
                continue;
            }

            if ($foundFaqItems) {
                $afterNodes[] = $node;
            } else {
                $beforeNodes[] = $node;
            }
        }

        $renderer = ContentIQImporter::$plugin->nodes;

        $result = [
            'richText'      => $renderer->render($beforeNodes),
            'extraRichText' => $renderer->render($afterNodes),
            '_faqItems'     => $faqItems,
        ];

        $actionButtons = $this->_buildActionButtonsMatrix($value);
        if (!empty($actionButtons)) {
            $result['actionButtons'] = $actionButtons;
        }

        return $result;
    }

    /**
     * Converts a ContentIQ postNodes array (ContentNode[]) to an actionButtons Matrix field value.
     *
     * Only ctaButton nodes are processed — all other node types are silently ignored.
     * Nodes with no label and no URL are skipped.
     *
     * @param string $handle Craft Matrix field handle (e.g. 'actionButtons').
     * @param mixed  $value  ContentNode[] from the ContentIQ postNodes array.
     * @return array<string, array>
     */
    private function _handleButtonNodes(string $handle, mixed $value): array
    {
        if (!is_array($value) || empty($value)) {
            return [$handle => []];
        }

        return [$handle => $this->_buildActionButtonsMatrix($value)];
    }

    /**
     * Builds an actionButtons Matrix value from the ctaButton nodes in a nodes array.
     *
     * Non-ctaButton nodes are ignored, so the full block nodes array can be passed
     * in directly. Buttons with neither a label nor a URL are skipped. Returns an
     * empty array when no buttons qualify.
     *
     * @param array $nodes ContentNode[] that may contain ctaButton nodes.
     * @return array<string, array> Matrix data keyed by 'new1', 'new2', …
     */
    private function _buildActionButtonsMatrix(array $nodes): array
    {
        $actionButtonsData = [];
        $btnCounter        = 0;

        foreach ($nodes as $node) {
            if (($node['type'] ?? '') !== 'ctaButton') {
                continue;
            }

            $label  = (string)($node['label'] ?? '');
            $url    = (string)($node['url'] ?? '');
            $target = $node['target'] ?? null;
            $asset  = $node['asset'] ?? null;

            if ($label === '' && $url === '' && empty($asset)) {
                continue;
            }

            $actionButtonsData['new' . (++$btnCounter)] = [
                'type'   => 'actionButton',
                'fields' => [
                    'actionButton' => [$this->_buildActionButtonLink($label, $url, $target, $asset)],
                ],
            ];
        }

        return $actionButtonsData;
    }

    /**
     * The resolved `cards.standalone` mapping, or null when the project's
     * (possibly overridden) `cards` block has none — which means "legacy
     * nested cards only".
     *
     * @return array{section: string, entryType: string, relationField: string, fields: array}|null
     */
    public function getStandaloneCardsConfig(): ?array
    {
        $cfg = $this->_mapping['cards']['standalone'] ?? null;

        return is_array($cfg) ? $cfg : null;
    }

    /**
     * Whether inline cards should be written as standalone entries on this
     * install: `standalone` is configured, the Cards section + entry type
     * exist, and the entryCards entry type has the relation field.
     *
     * When it's configured but unusable, warns (once per run) and returns
     * false so the caller takes the legacy nested-Matrix path unchanged.
     *
     * @param bool $warn Pass false for pure probes (prune bookkeeping) that
     *                   shouldn't raise the fallback warning on their own.
     * @return bool
     */
    public function standaloneCardsActive(bool $warn = true): bool
    {
        $cfg = $this->getStandaloneCardsConfig();
        if ($cfg === null) {
            return false;
        }

        $service = ContentIQImporter::$plugin->cards ?? null;
        $section = (string)($cfg['section'] ?? 'cards');
        $type    = (string)($cfg['entryType'] ?? 'standaloneCard');

        if ($service === null || !$service->isAvailable($section, $type)) {
            if ($warn && !$this->_standaloneFallbackWarned) {
                $this->_standaloneFallbackWarned = true;
                $this->_warnOnce("Cards section '{$section}' / entry type '{$type}' not found — falling back to nested manual cards");
            }

            return false;
        }

        $relationField = (string)($cfg['relationField'] ?? 'entries');
        $outerType     = (string)($this->_mapping['cards']['outerType'] ?? 'entryCards');

        if (!$this->_entryTypeHasField($outerType, $relationField)) {
            if ($warn) {
                $this->_warnOnce("Cards: '{$outerType}' has no '{$relationField}' field to relate standalone cards from — falling back to nested manual cards.");
            }

            return false;
        }

        return true;
    }

    /**
     * Turns detected-mode cards into standalone-entry specs.
     *
     * Pure apart from the image handler: each spec is
     * `['title' => string, 'fields' => [craftHandle => value]]`. The mapping's
     * `title` handle is split out as the native title (plain text, falling
     * back to "Card {1-based position}"); every other handle is resolved via
     * the normal field handlers. A missing button yields `[]` (not an omitted
     * key) so a re-sync clears a stale link.
     *
     * @param array[] $cards        ContentIQ `cards[]` items.
     * @param array   &$imageReport Image report array.
     * @param bool    $dryRun
     * @return array<int, array{title: string, fields: array<string, mixed>}>
     */
    public function buildStandaloneCardSpecs(array $cards, array &$imageReport, bool $dryRun = false): array
    {
        $fieldMap = $this->getStandaloneCardsConfig()['fields'] ?? [];
        $specs    = [];

        foreach (array_values($cards) as $index => $card) {
            $card   = is_array($card) ? $card : [];
            $title  = '';
            $fields = [];

            foreach ($fieldMap as $contentiqKey => [$craftHandle, $handlerType]) {
                $resolved = $this->_resolveFieldByHandler($handlerType, $craftHandle, $card[$contentiqKey] ?? null, $imageReport, $dryRun);

                foreach ($resolved as $handle => $value) {
                    if ($handle === 'title') {
                        $title = (string)$value;
                    } else {
                        $fields[$handle] = $value;
                    }
                }
            }

            $title = $title !== '' ? $title : 'Card ' . ($index + 1);

            // The starter's standaloneCard has a REQUIRED plain-text `cardTitle`
            // field; syncs save with validation off, but the CP refuses to save
            // a card with it blank. Mirror the entry title into it, only when
            // the layout has the field (older layouts: nothing, no warning).
            // A blockOverrides mapping may already have written cardTitle — keep it.
            if (!array_key_exists('cardTitle', $fields) && $this->_entryTypeHasField((string)($this->getStandaloneCardsConfig()['entryType'] ?? 'standaloneCard'), 'cardTitle')) {
                $fields['cardTitle'] = $title;
            }

            $specs[] = [
                'title'  => $title,
                'fields' => $fields,
            ];
        }

        return $specs;
    }

    /**
     * The outer-block fields that relate standalone cards: the relation field
     * (always), plus `cardsInThisBlock = 'automatic'` and `useChildPages =
     * false` ONLY when the entryCards layout has those fields. Missing
     * fields are warned about by the caller, never written.
     *
     * @param int[] $ids Standalone card entry ids, in order.
     * @return array{fields: array<string, mixed>, warnings: string[]}
     */
    public function standaloneBlockFields(array $ids): array
    {
        $cfg           = $this->getStandaloneCardsConfig() ?? [];
        $relationField = (string)($cfg['relationField'] ?? 'entries');
        $outerType     = (string)($this->_mapping['cards']['outerType'] ?? 'entryCards');
        $fields        = [$relationField => array_values($ids)];
        $warnings      = [];

        // Upgraded projects have no mode fields at all: nothing written, no warning.
        foreach (['cardsInThisBlock' => 'automatic', 'useChildPages' => false] as $handle => $value) {
            if ($this->_entryTypeHasField($outerType, $handle)) {
                $fields[$handle] = $value;
            }
        }

        return ['fields' => $fields, 'warnings' => $warnings];
    }

    /**
     * Builds a detected-mode cards block as standalone entries.
     *
     * @return array The {@see _buildBlock()} tuple.
     */
    private function _buildStandaloneDetectedCards(
        array $mapping,
        array $sourceFields,
        array $outerFields,
        array $reportedFields,
        array &$imageReport,
        bool $dryRun,
        array $nestedButtonsMeta,
    ): array {
        $cfg       = $this->getStandaloneCardsConfig();
        $outerType = (string)$mapping['outerType'];

        // The intro lands on richText; a layout without it would otherwise
        // drop the intro silently.
        if (isset($outerFields['richText']) && !$this->_entryTypeHasField($outerType, 'richText')) {
            unset($outerFields['richText']);
            $reportedFields = array_values(array_diff($reportedFields, ['richText']));
            $this->_warnOnce("Cards: '{$outerType}' has no 'richText' field — the block intro was not written.");
        }

        $cards = array_values(array_filter($sourceFields['cards'] ?? [], 'is_array'));
        $specs = $this->buildStandaloneCardSpecs($cards, $imageReport, $dryRun);
        $sync  = ContentIQImporter::$plugin->cards->sync($this->_pageId, $this->_blockId, $specs, $cfg, $dryRun);

        foreach ($sync['warnings'] as $warning) {
            $this->_warnOnce($warning);
        }

        if ($dryRun) {
            $this->_warnOnce(sprintf(
                "Cards block '%s' (dry run): would create %d, update %d and delete %d standalone card(s) — nothing written.",
                $this->_blockId,
                $sync['created'],
                $sync['updated'],
                $sync['deleted'],
            ));
        }

        $this->_cardsWritten = true;

        $block = $this->standaloneBlockFields($sync['ids']);
        foreach ($block['warnings'] as $warning) {
            $this->_warnOnce($warning);
        }

        foreach ($block['fields'] as $handle => $value) {
            $outerFields[$handle] = $value;
            $reportedFields[]     = $handle;
        }

        // Clear any legacy nested rows (emit the empty array, never omit it)
        // — only when the field exists, since an unknown handle would error.
        $innerMatrix = [];
        $legacyField = $mapping['innerMatrix']['outerField'] ?? null;
        if ($legacyField !== null && $this->_entryTypeHasField($outerType, $legacyField)) {
            $innerMatrix[$legacyField] = [];
        }

        return [$outerFields, $innerMatrix, $reportedFields, [], $nestedButtonsMeta];
    }

    /**
     * Writes a legacy cards mode field (`cardsInThisBlock` / `useChildPages`)
     * only when the entryCards layout has it. A field removed from the layout
     * is dropped by Craft, but one deleted from the project throws on set —
     * and absence is the normal upgraded state, so there is no warning.
     * Records the handle once in $reportedFields.
     */
    private function _setModeField(array &$fields, array &$reportedFields, string $handle, mixed $value): void
    {
        $outerType = (string)($this->_mapping['cards']['outerType'] ?? 'entryCards');

        if (!$this->_entryTypeHasField($outerType, $handle)) {
            return;
        }

        $fields[$handle] = $value;

        if (!in_array($handle, $reportedFields, true)) {
            $reportedFields[] = $handle;
        }
    }

    /**
     * Surfaces a prune result: stale-delete warnings always, and in a dry run
     * the planned delete count.
     *
     * @param array{deleted: int, warnings: string[]} $result
     */
    private function _reportCardPrune(array $result, bool $dryRun, string $label): void
    {
        foreach ($result['warnings'] as $warning) {
            $this->_warnOnce($warning);
        }

        if ($dryRun && $result['deleted'] > 0) {
            $this->_warnOnce(sprintf('%s (dry run): would delete %d standalone card(s) — nothing written.', $label, $result['deleted']));
        }
    }

    /**
     * Builds cards block in 'pages' or 'children' mode.
     *
     * Returns outer fields and deferred card references that will be resolved
     * by SyncJob pass 2 (kept in memory, never persisted to Craft).
     *
     * A single-page selection in pages mode is written like any other
     * selection (`entries` = [page], automatic mode); the template expands a
     * single selected parent to its children — see docs/block-mapping.md.
     *
     * @param string $cardMode       'pages' or 'children'.
     * @param array  $sourceFields   Block fields from ContentiQ export.
     * @param array  $outerFields    Existing outer fields (modified in place).
     * @param array  $reportedFields Field names being reported (modified in place).
     * @param array  &$imageReport   Image report array.
     * @param bool   $dryRun         If true, skips image processing.
     * @param string $hostPageSlug   Slug of the page being imported.
     * @return array{0: array, 1: array}
     *         [additionalOuterFields, cardRefs] where cardRefs = ['mode' => mode, 'refs'|'parent' => ...]
     */
    private function _buildCardsByMode(
        string $cardMode,
        array $sourceFields,
        array &$outerFields,
        array &$reportedFields,
        array &$imageReport,
        bool $dryRun,
        string $hostPageSlug,
    ): array {
        $additionalFields = [];
        $cardRefs = ['mode' => $cardMode];

        if ($cardMode === 'pages') {
            // Resolve intro field
            if (!isset($outerFields['richText']) && isset($sourceFields['intro'])) {
                $resolved = $this->_handleNodes('richText', $sourceFields['intro'] ?? []);
                foreach ($resolved as $handle => $fieldValue) {
                    $additionalFields[$handle] = $fieldValue;
                    $reportedFields[] = $handle;
                }
            }

            $cards = $sourceFields['cards'] ?? [];

            // A single selected page is written like any other selection:
            // automatic mode with `entries` = [page]. The front-end template
            // expands a single selected PARENT entry to its children, so one
            // card here may render as that page's child cards (documented in
            // docs/block-mapping.md "Cards block"). The old nested `card` row
            // with `useEntryCardDetails` is gone — that field exists in no
            // project.
            $this->_setModeField($additionalFields, $reportedFields, 'cardsInThisBlock', 'automatic');
            $this->_setModeField($additionalFields, $reportedFields, 'useChildPages', false);

            $pageRefs = [];
            foreach ($cards as $card) {
                if (isset($card['page']['slug'])) {
                    $pageRefs[] = [
                        'slug' => $card['page']['slug'],
                        'id' => $card['page']['id'] ?? null,
                    ];
                }
            }
            $cardRefs['refs'] = $pageRefs;

        } elseif ($cardMode === 'children') {
            // Resolve intro field
            if (!isset($outerFields['richText']) && isset($sourceFields['intro'])) {
                $resolved = $this->_handleNodes('richText', $sourceFields['intro'] ?? []);
                foreach ($resolved as $handle => $fieldValue) {
                    $additionalFields[$handle] = $fieldValue;
                    $reportedFields[] = $handle;
                }
            }

            $parent = $sourceFields['parent'] ?? null;
            $parentSlug = $parent['slug'] ?? null;
            $parentId = $parent['id'] ?? null;

            $this->_setModeField($additionalFields, $reportedFields, 'cardsInThisBlock', 'automatic');

            // Check if parent equals host page
            if ($parentSlug && $parentSlug === $hostPageSlug) {
                // Parent is the host page — use live children query
                $this->_setModeField($additionalFields, $reportedFields, 'useChildPages', true);
                // No deferred ref needed
            } else {
                // Arbitrary parent — defer resolution to pass 2
                $this->_setModeField($additionalFields, $reportedFields, 'useChildPages', false);
                $cardRefs['parent'] = [
                    'slug' => $parentSlug ?? '',
                    'id' => $parentId,
                ];
                // Retain the raw intro nodes (in memory only, like all deferred
                // refs) so pass 2 can build manual fallback cards from the
                // block's own prose if the parent slug never resolves.
                $cardRefs['intro'] = $sourceFields['intro'] ?? [];
            }
        }

        return [$additionalFields, $cardRefs];
    }

    /**
     * Builds manual fallback card rows from a children-mode block's intro nodes.
     *
     * Children mode exports no card items — only {mode, intro, parent} — but the
     * intro sweep carries everything in the marked range, including the per-card
     * headings and ctaButtons from the source prose. When pass 2 cannot resolve
     * the parent slug (page not exported yet), this parses that prose back into
     * cards so the block renders real manual cards instead of nothing.
     *
     * The card pattern rule mirrors detected mode in ContentiQ's serialisers
     * (Cards.ts / ProseMirrorBlockBuilder): the card heading level is the
     * most prominent (lowest-numbered) level >= 2 appearing 2+ times. Nodes
     * before the first card heading are the true intro; each card heading
     * starts an item whose paragraphs/lists become the body and whose
     * ctaButtons become the buttons (all collected in order; `button` is the first).
     *
     * Items are built through the standard cards innerMatrix mapping so the
     * fallback uses the same field handlers as detected-mode cards
     * (heading → cardTitle, body → cardText, button → actionButtonLabel).
     * No repeating pattern ⇒ cardCount 0, and the caller keeps the block as-is.
     *
     * @param array $introNodes ContentNode[] retained in the deferred ref.
     * @return array{introHtml: string, cardRows: array<string, array>, cardCount: int}
     */
    public function buildChildrenFallbackCards(array $introNodes): array
    {
        $none = ['introHtml' => '', 'cardRows' => [], 'cardCount' => 0];

        $innerConfig = $this->_mapping['cards']['innerMatrix'] ?? null;
        $split       = $innerConfig !== null ? $this->_splitChildrenFallbackItems($introNodes) : null;
        if ($split === null) {
            return $none;
        }

        // Build rows through the standard mapping. Intro nodes carry no images,
        // so dryRun=true is safe and guarantees no download side effects.
        $imageReport = [];
        $cardRows    = [];
        $counter     = 0;

        foreach ($split['items'] as $item) {
            [$innerFields] = $this->_buildSingleInnerEntry($innerConfig, $item, $imageReport, true);
            $cardRows['new' . (++$counter)] = [
                'type'   => $innerConfig['innerType'],
                'fields' => $innerFields,
            ];
        }

        return [
            'introHtml' => ContentIQImporter::$plugin->nodes->render($split['trueIntro']),
            'cardRows'  => $cardRows,
            'cardCount' => count($cardRows),
        ];
    }

    /**
     * Standalone-entry twin of {@see buildChildrenFallbackCards()}: the same
     * prose parsing, but the items become standalone card specs (see
     * {@see buildStandaloneCardSpecs()}) instead of nested Matrix rows.
     *
     * @param array $introNodes ContentNode[] retained in the deferred ref.
     * @return array{introHtml: string, specs: array<int, array{title: string, fields: array}>, cardCount: int}
     */
    public function buildChildrenFallbackCardSpecs(array $introNodes): array
    {
        $split = $this->_splitChildrenFallbackItems($introNodes);
        if ($split === null) {
            return ['introHtml' => '', 'specs' => [], 'cardCount' => 0];
        }

        $imageReport = [];
        $specs       = $this->buildStandaloneCardSpecs($split['items'], $imageReport, true);

        return [
            'introHtml' => ContentIQImporter::$plugin->nodes->render($split['trueIntro']),
            'specs'     => $specs,
            'cardCount' => count($specs),
        ];
    }

    /**
     * Splits a children-mode block's intro nodes into the true intro and
     * detected-mode-shaped card items (see {@see buildChildrenFallbackCards()}
     * for the card pattern rule). Null when there is no repeating card pattern.
     *
     * @param array $introNodes
     * @return array{trueIntro: array, items: array[]}|null
     */
    private function _splitChildrenFallbackItems(array $introNodes): ?array
    {
        if (empty($introNodes)) {
            return null;
        }

        // Pre-scan: count qualifying heading levels to find the card pattern.
        $levelCounts = [];
        foreach ($introNodes as $node) {
            if (($node['type'] ?? '') === 'heading'
                && (int)($node['level'] ?? 0) >= 2
                && trim((string)($node['text'] ?? '')) !== ''
            ) {
                $level = (int)$node['level'];
                $levelCounts[$level] = ($levelCounts[$level] ?? 0) + 1;
            }
        }

        $cardLevels = array_keys(array_filter($levelCounts, fn(int $count): bool => $count >= 2));
        sort($cardLevels);
        $cardHeadingLevel = $cardLevels[0] ?? null;

        if ($cardHeadingLevel === null) {
            return null;
        }

        // Split: true intro before the first card heading, then one item per
        // card heading, shaped exactly like a detected-mode card item.
        $trueIntro = [];
        $items     = [];
        $current   = null;

        foreach ($introNodes as $node) {
            $type = $node['type'] ?? '';
            $isCardHeading = $type === 'heading'
                && (int)($node['level'] ?? 0) === $cardHeadingLevel
                && trim((string)($node['text'] ?? '')) !== '';

            if ($isCardHeading) {
                if ($current !== null) {
                    $items[] = $current;
                }
                $current = [
                    'heading' => array_diff_key($node, ['type' => true]),
                    'body'    => [],
                    'button'  => null,
                    'buttons' => [],
                    'image'   => null,
                ];
            } elseif ($current === null) {
                $trueIntro[] = $node;
            } elseif ($type === 'ctaButton') {
                // Collect every button in order (schema 1.6.0 shape);
                // `button` is the first, kept for older consumers.
                $cardButton = [
                    'label'  => (string)($node['label'] ?? ''),
                    'url'    => (string)($node['url'] ?? ''),
                    'target' => $node['target'] ?? null,
                ];
                if (!empty($node['asset'])) {
                    $cardButton['asset'] = (string)$node['asset'];
                }
                $current['buttons'][] = $cardButton;
                $current['button'] = $current['buttons'][0];
            } else {
                $current['body'][] = $node;
            }
        }

        if ($current !== null) {
            $items[] = $current;
        }

        return ['trueIntro' => $trueIntro, 'items' => $items];
    }

    /**
     * Builds a single Verbb Hyper Url link array for an action button.
     *
     * Inert URLs (empty, null, '#', or a bare scheme) fall back to the
     * 'https://' placeholder so editors can set the destination in the CMS
     * after import — see {@see LinkHelper::hyperInertUrl()}. Thin wrapper
     * around {@see LinkHelper::hyperUrlLink()}.
     *
     * @param string $label  Button text.
     * @param string $url    Destination URL (may be empty).
     * @param mixed  $target The button's `target` value from the export (e.g. `'_blank'`, null).
     * @param mixed  $asset  The button's ContentiQ asset storage key (schema 1.7.0), if any. When it
     *                       resolves to a Craft asset a Hyper Asset link is written instead of a Url link.
     * @return array<string, mixed>
     */
    private function _buildActionButtonLink(string $label, string $url, mixed $target = null, mixed $asset = null): array
    {
        $assetId = ContentIQImporter::$plugin->nodes->assetIdForKey($asset);

        return LinkHelper::hyperButtonLink($label, $url, $target, $assetId);
    }
}
