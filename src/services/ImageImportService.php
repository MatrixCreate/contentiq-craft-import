<?php

namespace matrixcreate\contentiqimporter\services;

use Craft;
use craft\db\Query;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\helpers\Assets;
use craft\helpers\Db;
use craft\models\Volume;
use craft\models\VolumeFolder;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\RequestOptions;
use matrixcreate\contentiqimporter\ContentIQImporter;
use matrixcreate\contentiqimporter\helpers\AssetFingerprint;
use matrixcreate\contentiqimporter\helpers\UnsortedFiles;
use matrixcreate\contentiqimporter\helpers\UrlSafety;
use Throwable;
use yii\base\Component;
use yii\base\Exception;

/**
 * Handles downloading remote images and importing them as Craft assets.
 *
 * Idempotent: if the image's key has already been mapped to a live Craft
 * asset (contentiq_asset_syncs), that asset is reused — the key is the
 * upstream asset's stable storage path and is globally unique, so this is
 * collision-proof across pages/projects that happen to share a filename —
 * UNLESS the mapping itself is untrustworthy, a leftover of the old
 * filename-collapse bug where several DIFFERENT keys ended up mapped to one
 * shared element. `_isOldestMappingOwner()` self-heals that at Step A: the
 * oldest mapping row keeps the element, every other key's row is dropped
 * and re-resolves as its own asset (with a per-item warning). When the key
 * is unmapped, an asset with the same filename in the target folder is
 * reused as a fallback, but ONLY if that asset isn't already mapped to a
 * DIFFERENT key (`_isClaimedByKeyMapping()`) — two independent ContentiQ
 * assets sharing a filename (every page having its own "hero.jpg" is the
 * common shape) are never collapsed onto one Craft element just because
 * they landed in the same folder. A claimed hit is treated as no match,
 * and a fresh asset is created instead (the key mapping is recorded for
 * next time). Otherwise the file is downloaded and a new asset created.
 * Running the import twice does NOT duplicate assets.
 *
 * Failed downloads are non-fatal: the method returns null and logs a warning.
 * Callers should treat null as "leave field empty" and continue.
 *
 * Two independent targets can be prepared per run — `prepare()` for images
 * (`importFromField()`) and `prepareDocuments()` for non-image files
 * (`importFile()`, e.g. PDFs) — each resolving its own volume/folder pair.
 * Under `assetFolderStrategy: 'sitemap'` (see ImportService/AssetFolderPath)
 * both targets also carry a legacy flat-folder Step B fallback and relocate
 * a reused asset that's drifted from the resolved folder — see
 * docs/assets.md.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.0.0
 */
class ImageImportService extends Component
{
    // Public Constants
    // =========================================================================

    /**
     * Download cap for images and documents: 25 MiB.
     */
    public const MAX_IMAGE_BYTES = 25 * 1024 * 1024;

    /**
     * Default download cap for video files: 200 MiB (`maxVideoBytes` config).
     */
    public const DEFAULT_MAX_VIDEO_BYTES = 200 * 1024 * 1024;

    /** @var string Report line when the galleries on locked pages can't be read. */
    private const UNCHECKED_GALLERY = 'This page’s gallery couldn’t be updated because locked galleries couldn’t be checked. Sync again to update it.';

    /**
     * Filename extensions treated as video for the larger size cap.
     */
    public const VIDEO_EXTENSIONS = ['mp4', 'webm', 'mov', 'm4v', 'ogv'];

    // Private Properties
    // =========================================================================

    /**
     * Cached images-target volume instance, resolved once per import run.
     *
     * @var Volume|null
     */
    private ?Volume $_volume = null;

    /**
     * Cached images-target folder instance, resolved once per import run.
     *
     * @var VolumeFolder|null
     */
    private ?VolumeFolder $_folder = null;

    /**
     * The exact folder path string `prepare()` was called with this run —
     * NOT derived from `$_folder->path` (Craft's `VolumeFolder::$path`
     * carries a trailing slash, so re-deriving from it would need an
     * `rtrim()` at every call site). Exposed via `getPreparedFolderPath()`
     * for MatrixBuilder's Image Gallery `assetFolder` handler, which needs
     * the page's already-resolved folder as the base for
     * `AssetFolderPath::withSubfolder()` — `_resolveFieldByHandler()` itself
     * is never given the page's folder. See docs/assets.md (Image Gallery).
     *
     * @var string|null
     */
    private ?string $_folderPath = null;

    /**
     * Whether a reused image whose current folder differs from the resolved
     * target should be moved there — `'sitemap'` `assetFolderStrategy` only.
     * See `prepare()` and `_relocateIfNeeded()`.
     *
     * @var bool
     */
    private bool $_relocate = false;

    /**
     * Craft VolumeFolder ids that `_relocateIfNeeded()` must never move an
     * asset OUT of this run — R9, Image Gallery folder mode (docs/assets.md).
     * A block image (hero/card/text_and_media) that also happens to sit
     * inside a page's folder-mode gallery folder would otherwise be relocated
     * out of it by the normal sitemap-relocation behaviour, silently
     * shrinking the gallery. Populated by `setProtectedFolderIds()` — see
     * `ImportService::setProtectedFolderIds()` call sites for when/why.
     * Reset to empty on every `prepare()` call (once per page) so a previous
     * page's protected set can never leak into the next one's `assets[]`
     * filing step (which runs BEFORE this run's own protected set is known —
     * see `ImportService`).
     *
     * @var int[]
     */
    private array $_protectedFolderIds = [];

    /**
     * @var int[] This page's gallery folders, known before its files are filed
     *            (the protected set only afterwards). See setGalleryFolderIds().
     */
    private array $_galleryFolderIds = [];

    /**
     * @var int[] Folders a locked page's galleries show, while its own files
     *            are filed: nothing enters, leaves or moves inside one.
     */
    private array $_frozenFolderIds = [];

    /**
     * The folders that galleries show: folder id => owner id => whether its
     * sync row is locked (no row counts as not). Nothing enters or leaves a
     * folder a locked page shows. Read on the first move or download of a run;
     * false = couldn't be read.
     *
     * @var array<int, array<int, bool>>|false|null
     */
    private array|false|null $_lockedGalleries = null;

    /** @var array<int, true> Pages this run has synced: not locked for the rest of it. */
    private array $_runEntryIds = [];

    /** @var array<int, true> Pages with no sync row that this run skips as locked. */
    private array $_heldEntryIds = [];

    /** @var array<int, string> Locked pages' titles looked up for report lines. */
    private array $_pageTitles = [];

    /** @var int|null The page being imported, whose own galleries don't count. */
    private ?int $_ownEntryId = null;

    /** @var array<int, array{0: string, 1: int[]}> Assets this page's galleries didn't get: id => [_galleryLock() reason, locked pages]. */
    private array $_keptFromGalleries = [];

    /** @var array<int, true> Folders this page's images are filed into, for moveReplacedFromProtectedFolders(). */
    private array $_filedFolderIds = [];

    /** @var array<string, true> This page's files already reported as not imported. */
    private array $_reportedFailures = [];

    /** @var array<int|string, array{0: string, 1: bool, 2: int[], 3: int}> Files not in their usual folder: [reason, a later sync can move it, locked pages, the usual folder's id]. */
    private array $_diverted = [];

    /** @var array<string, int[]> This page's file list: key => the folders it names for it. */
    private array $_listedPlaces = [];

    /**
     * Legacy (flat-strategy) base folder path to fall back to in Step B when
     * a filename isn't found in the resolved sitemap folder — where an asset
     * synced before this feature existed still lives. Null under the `'flat'`
     * strategy (the resolved target folder already IS that base folder, so a
     * separate fallback lookup would be redundant). See `prepare()`.
     *
     * @var string|null
     */
    private ?string $_legacyFolderPath = null;

    /**
     * Cached non-image ("documents") target volume instance, resolved once
     * per import run — only set when the page actually carries `files[]`.
     *
     * @var Volume|null
     */
    private ?Volume $_documentVolume = null;

    /**
     * Cached non-image ("documents") target folder instance. See `$_folder`.
     *
     * @var VolumeFolder|null
     */
    private ?VolumeFolder $_documentFolder = null;

    /**
     * Documents-volume counterpart of `$_relocate`. See `prepareDocuments()`.
     *
     * @var bool
     */
    private bool $_documentRelocate = false;

    /**
     * Documents-volume counterpart of `$_legacyFolderPath`. See `prepareDocuments()`.
     *
     * @var string|null
     */
    private ?string $_documentLegacyFolderPath = null;

    /**
     * Dev-only bypass of the SSRF public-host refusal in `_download()` —
     * `allowPrivateAssetUrls` in config/contentiq.php, set via
     * `setAllowPrivateAssetUrls()`. Re-checked against
     * `Craft::$app->getConfig()->getGeneral()->devMode` at the point of use
     * (`_privateUrlBypassActive()`), not just trusted here, so a value that
     * somehow survives into a production request is still inert. See
     * docs/assets.md.
     *
     * @var bool
     */
    private bool $_allowPrivateAssetUrls = false;

    /**
     * Download size cap, in bytes, for video files (by extension) — see
     * `setMaxVideoBytes()`. Images and documents keep `MAX_IMAGE_BYTES`.
     *
     * @var int
     */
    private int $_maxVideoBytes = self::DEFAULT_MAX_VIDEO_BYTES;

    /**
     * Whether the private-URL bypass notice has already been logged this
     * run — logged once, not once per asset. See `_logPrivateUrlBypassOnce()`.
     *
     * @var bool
     */
    private bool $_privateUrlBypassLogged = false;

    /**
     * Why the last download failed, in words a person can read — see
     * `getLastError()`.
     *
     * @var string|null
     */
    private ?string $_lastError = null;

    // Public Methods
    // =========================================================================

    /**
     * Resolves the configured images volume and folder, caching both for the run.
     *
     * Must be called once before any importFromField() calls. Throws if the
     * volume handle is not found — this is a fatal configuration error — UNLESS
     * $dryRun is true, in which case a missing volume or folder is left
     * unresolved (no throw, no DB writes) and importFromField() reports each
     * image as a would-be new import.
     *
     * @param string      $volumeHandle     e.g. 'images'
     * @param string      $folderPath       e.g. 'contentiq', or a per-page sitemap path.
     * @param bool        $dryRun           Read-only resolve — never creates the folder record.
     * @param bool        $relocate         Whether a Step A/B reuse whose current folder
     *                                      differs from `$folderPath` should be moved there.
     *                                      Only ever true under `assetFolderStrategy: 'sitemap'`
     *                                      — see docs/assets.md.
     * @param string|null $legacyFolderPath The flat-strategy base folder to also check in
     *                                      Step B (assets synced before the sitemap folder
     *                                      structure existed). Ignored unless `$relocate` is
     *                                      true and differs from `$folderPath`.
     * @return void
     * @throws Exception if the volume handle cannot be resolved (non-dry-run only).
     */
    public function prepare(
        string $volumeHandle,
        string $folderPath,
        bool $dryRun = false,
        bool $relocate = false,
        ?string $legacyFolderPath = null,
    ): void {
        [$this->_volume, $this->_folder] = $this->_resolveVolumeAndFolder($volumeHandle, $folderPath, $dryRun, 'assetVolume');
        $this->_folderPath       = $folderPath;
        $this->_relocate         = $relocate;
        $this->_legacyFolderPath = ($relocate && $legacyFolderPath !== null && $legacyFolderPath !== $folderPath)
            ? $legacyFolderPath
            : null;
        // See $_protectedFolderIds — this run's page hasn't been scanned for
        // Image Gallery folder-mode blocks yet (that happens later, right
        // before MatrixBuilder::build() — see ImportService), so start empty
        // rather than carrying over whatever the previous page set.
        $this->_protectedFolderIds = [];
        $this->_galleryFolderIds   = [];
        $this->_listedPlaces       = [];
        $this->_frozenFolderIds    = [];
        $this->_keptFromGalleries  = [];
        $this->_diverted           = [];
        $this->_ownEntryId         = null;
        $this->_filedFolderIds     = [];
    }

    /**
     * Documents-volume counterpart of `prepare()` — resolves the configured
     * non-image volume and folder for the run. Only called by a caller that
     * actually has `files[]` to import; a project with no `documentVolume`
     * configured (or no such volume in Craft) never has this called and
     * never throws.
     *
     * @param string      $volumeHandle     e.g. 'documents'
     * @param string      $folderPath       Same page folder `prepare()` was given.
     * @param bool        $dryRun           See `prepare()`.
     * @param bool        $relocate         See `prepare()`.
     * @param string|null $legacyFolderPath See `prepare()`.
     * @return void
     * @throws Exception if the volume handle cannot be resolved (non-dry-run only).
     */
    public function prepareDocuments(
        string $volumeHandle,
        string $folderPath,
        bool $dryRun = false,
        bool $relocate = false,
        ?string $legacyFolderPath = null,
    ): void {
        [$this->_documentVolume, $this->_documentFolder] = $this->_resolveVolumeAndFolder($volumeHandle, $folderPath, $dryRun, 'documentVolume');
        $this->_documentRelocate         = $relocate;
        $this->_documentLegacyFolderPath = ($relocate && $legacyFolderPath !== null && $legacyFolderPath !== $folderPath)
            ? $legacyFolderPath
            : null;
    }

    /**
     * Imports an image from a ContentIQ image field value.
     *
     * Accepts the raw image object from the JSON:
     *   { "key": "path/to/file.jpg", "url": "https://...", "alt": null }
     *
     * Returns the Craft asset ID on success, null on failure or if the image
     * field is empty (no url). Targets the volume/folder resolved by
     * `prepare()`, unless `$folderPathOverride` names a different folder
     * (within the same volume) — used only by the page-level `assets[]`
     * filing step for an item carrying its own ContentIQ per-page `folder`.
     *
     * @param array|null  $imageField         Raw image object from ContentIQ JSON.
     * @param bool        $dryRun             If true, resolves what would happen without downloading.
     * @param string|null $folderPathOverride Full folder path (within the `prepare()`d volume)
     *                                        to use instead of the cached page folder.
     * @param int|null    $maxBytes           Per-call download cap overriding the extension-based
     *                                        default (used for hero videos — `maxHeroVideoBytes`).
     *                                        Never touches the run-wide `maxVideoBytes` state.
     * @return array{id: int|null, filename: string, reused: bool, relocated: bool, warning: string|null}|null
     *   Returns null if the image field is empty or unusable.
     */
    public function importFromField(?array $imageField, bool $dryRun = false, ?string $folderPathOverride = null, ?int $maxBytes = null, bool $keepInPlace = false): ?array
    {
        return $this->_importAsset($imageField, $dryRun, true, $folderPathOverride, $maxBytes, $keepInPlace);
    }

    /**
     * Whether Craft already has the image an import would reuse, by its key or
     * by its name in the prepared folders. Reads only. Call after prepare().
     *
     * @param array $image The wire image object.
     */
    public function hasImage(array $image, bool $dryRun = false): bool
    {
        $assetKey = (string)($image['key'] ?? '');

        if ($this->_placedAssetId($assetKey, null) !== null) {
            return true;
        }

        if ($this->_volume === null) {
            return false;
        }

        $filename = $this->_targetFilename($image);
        $legacy   = $this->_legacyFolderPath !== null
            ? $this->_resolveFolderByPath($this->_volume, $this->_legacyFolderPath, true)
            : null;

        foreach (array_filter([$this->_folder, $legacy]) as $folder) {
            if ($this->_sameNameAssetId($assetKey, $this->_volume, $folder, $filename, $dryRun) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Forgets the failures reported so far. importPage() and
     * importPageAssetsOnly() call it first, so every page says its own.
     */
    public function forgetFailureReports(): void
    {
        $this->_reportedFailures = [];
    }

    /**
     * What makes a wire file the same file: its key, else its url. Never its
     * name. '' when it has neither.
     */
    public static function fileId(array $file): string
    {
        $key = (string)($file['key'] ?? '');

        return $key !== '' ? $key : (string)($file['url'] ?? '');
    }

    /**
     * True the first time a file's failed import is reported on a page, so one
     * file gets one line whichever step tried it. A file with no key or url is
     * never taken for another.
     *
     * @param array $file The wire object.
     */
    public function claimFailureReport(array $file): bool
    {
        $id = self::fileId($file);

        if ($id === '') {
            return true;
        }

        if (isset($this->_reportedFailures[$id])) {
            return false;
        }

        return $this->_reportedFailures[$id] = true;
    }

    /**
     * Non-image counterpart of `importFromField()` — imports a ContentIQ
     * `files[]` item (e.g. a PDF) into the volume/folder resolved by
     * `prepareDocuments()`. Same shape, guards, and idempotency as
     * `importFromField()`, minus alt-text handling (documents have none).
     *
     * @param array|null  $fileField          Raw file object from ContentIQ JSON.
     * @param bool        $dryRun             See `importFromField()`.
     * @param string|null $folderPathOverride See `importFromField()`.
     * @param bool        $keepInPlace        Linked assets (`linked_assets[]`, schema 1.7.0): an asset that
     *                                        already exists is reused where it is, never relocated, and
     *                                        the legacy-folder fallback is skipped. A missing one is
     *                                        still downloaded into the prepared folder.
     * @return array{id: int|null, filename: string, reused: bool, relocated: bool, warning: string|null}|null
     */
    public function importFile(?array $fileField, bool $dryRun = false, ?string $folderPathOverride = null, bool $keepInPlace = false): ?array
    {
        return $this->_importAsset($fileField, $dryRun, false, $folderPathOverride, null, $keepInPlace);
    }

    /**
     * Imports one file from ContentiQ's `unfiled` list into the folder last
     * `prepare()`d (images) or `prepareDocuments()`d (anything else).
     *
     * Differs from the page path in three ways: it never adopts an existing
     * asset by filename (only its key says it is the same file); a file already
     * here is moved to the prepared folder, within its own volume, because this
     * pass is the one that places page-less files; and a new asset and its key
     * are written together, so a stopped run can't leave one without the other.
     *
     * Size limits are the page files' own (`MAX_IMAGE_BYTES`, or
     * `maxVideoBytes` for a video); Craft's allowed file types apply when the
     * asset is saved.
     *
     * @param array $item    The list's item (`assets[]` shape).
     * @param bool  $isImage Selects the images or documents target.
     * @return array{id: int|null, filename: string, reused: bool, relocated: bool, warning: string|null}|null
     *   Null on failure — see `getLastError()`.
     */
    public function importUnfiled(array $item, bool $isImage): ?array
    {
        $this->_lastError = null;

        return $this->_importAsset($item, false, $isImage, unfiled: true);
    }

    /**
     * Why the last `importUnfiled()` returned null, when a download or save
     * said why.
     *
     * @return string|null
     */
    public function getLastError(): ?string
    {
        return $this->_lastError;
    }

    /**
     * The current page's resolved images-target folder path, as passed to
     * `prepare()` — the base `AssetFolderPath::withSubfolder()` needs to
     * append a per-item sub-folder. Null before `prepare()` has ever been
     * called this run. See `$_folderPath`.
     *
     * @return string|null
     */
    public function getPreparedFolderPath(): ?string
    {
        return $this->_folderPath;
    }

    /**
     * The current page's resolved images-target volume — the "expected
     * volume" an Image Gallery folder-mode `assetFolder` resolution must
     * sit in before its UID is trusted (`AssetFolderField` performs no
     * validation of its own — see docs/assets.md). Null before `prepare()`
     * has ever been called this run, or when the configured `assetVolume`
     * couldn't be resolved.
     *
     * @return Volume|null
     */
    public function getPreparedVolume(): ?Volume
    {
        return $this->_volume;
    }

    /**
     * Public counterpart of `_resolveFolderByPath()`, scoped to this run's
     * already-`prepare()`d images volume. Used by MatrixBuilder's Image
     * Gallery `assetFolder` handler (resolving a folder-mode gallery's
     * target folder to write its UID) and by `ImportService`'s R9
     * protected-folder-set computation (resolving the same folder to its
     * Craft id — see `setProtectedFolderIds()`). Same dry-run/real-run split
     * as every other folder lookup here: `findFolder()` (read-only, never
     * creates a folder record) on dry-run/CP Preview, and
     * `ensureFolderByFullPathAndVolume()` only on a real run. Returns null
     * (no throw) when the images volume itself is unresolved — a
     * misconfigured `assetVolume`, or `prepare()` never called this run.
     *
     * @param string $path   Full folder path within the prepared images volume.
     * @param bool   $dryRun
     * @return VolumeFolder|null
     */
    public function resolveFolderByPath(string $path, bool $dryRun): ?VolumeFolder
    {
        if ($this->_volume === null) {
            return null;
        }

        return $this->_resolveFolderByPath($this->_volume, $path, $dryRun);
    }

    /**
     * Sets this run's R9 protected-folder-id set — see `$_protectedFolderIds`.
     * Call after this page's own `assets[]` have been filed (so a folder-mode
     * gallery's own folder already exists by the time block images resolve)
     * and before any block image import (`MatrixBuilder::build()`) — see
     * `ImportService`'s call sites in `importPage()`/`_importCollectionChild()`.
     *
     * @param int[] $folderIds
     * @return void
     */
    public function setProtectedFolderIds(array $folderIds): void
    {
        $this->_protectedFolderIds = array_map('intval', $folderIds);
    }

    /**
     * The folders this page's folder-mode galleries show, set before its files
     * are filed: a same-named file the adoption refuses there gets a set-aside
     * row. Unlike setProtectedFolderIds() it stops nothing being moved.
     *
     * @param int[] $folderIds
     * @return void
     */
    public function setGalleryFolderIds(array $folderIds): void
    {
        $this->_galleryFolderIds = array_map('intval', $folderIds);
    }

    /**
     * A locked page's gallery folders, set before its files are filed: see
     * `$_frozenFolderIds`. Unlike the two sets above it redirects nothing.
     *
     * @param int[] $folderIds
     * @return void
     */
    public function setFrozenFolderIds(array $folderIds): void
    {
        $this->_frozenFolderIds = array_map('intval', $folderIds);
    }

    /**
     * Drops the locked pages' gallery folders, so the next move reads them
     * afresh. Call at the start of each run, page batch and Unsorted pass.
     *
     * @param int[] $runEntryIds  Pages this run has already synced.
     * @param int[] $heldEntryIds Pages with no sync row that this run skips as
     *                            locked, from unsyncedMatchedEntryIds().
     * @return void
     */
    public function forgetLockedGalleries(array $runEntryIds = [], array $heldEntryIds = []): void
    {
        $this->_lockedGalleries = null;
        $this->_runEntryIds     = array_fill_keys(array_map('intval', $runEntryIds), true);
        $this->_heldEntryIds    = array_fill_keys(array_map('intval', $heldEntryIds), true);
        // Not in prepare(): the Unsorted pass calls that for every file.
        $this->_pageTitles      = [];
    }

    /**
     * A page this run has just written: its galleries no longer count as locked.
     *
     * @param int $entryId
     * @return void
     */
    public function addRunEntry(int $entryId): void
    {
        $this->_runEntryIds[$entryId] = true;
    }

    /**
     * The page being imported, which may have no sync row yet. Call after
     * prepare().
     *
     * @param int|null $entryId
     * @return void
     */
    public function setOwnEntry(?int $entryId): void
    {
        $this->_ownEntryId = $entryId;
    }

    /**
     * The Image Gallery entry type and field handles, from the `image_gallery`
     * mapping (`blockOverrides` included). Null when it names none.
     *
     * @return array{type: string, source: string, folder: string}|null
     */
    public function getGalleryMapping(): ?array
    {
        $defaults  = require dirname(__DIR__) . '/config/defaults.php';
        $config    = Craft::$app->getConfig()->getConfigFromFile('contentiq');
        $overrides = is_array($config) ? ($config['blockOverrides'] ?? []) : [];
        $mapping   = array_replace($defaults, $overrides)['image_gallery'] ?? [];

        $type   = $mapping['outerType'] ?? null;
        $source = $mapping['outerFields']['source'][0] ?? null;
        $folder = $mapping['outerFields']['folder'][0] ?? null;

        return $type && $source && $folder ? ['type' => $type, 'source' => $source, 'folder' => $folder] : null;
    }

    /**
     * The folders that gallery blocks in "folders" mode show.
     *
     * @param iterable $blocks  Gallery entries as they are in Craft.
     * @param array    $mapping From getGalleryMapping().
     * @return int[]
     */
    public function galleryFolderIdsShownBy(iterable $blocks, array $mapping): array
    {
        return array_keys($this->_galleryFolderOwners($blocks, $mapping));
    }

    /**
     * Where this page's own file list puts each file: an old copy also leaves a
     * gallery folder when its file has been moved out of it and replaced.
     *
     * @param array<string, int[]> $places Key => folder ids (0 for one not made yet).
     * @return void
     */
    public function setListedPlaces(array $places): void
    {
        $this->_listedPlaces = $places;
    }

    /**
     * Enables (or disables) the dev-only SSRF-refusal bypass for this run's
     * downloads — `allowPrivateAssetUrls` in config/contentiq.php. Call
     * before any `importFromField()`/`importFile()` call; a project that
     * never calls this defaults to false, i.e. today's behaviour.
     *
     * Only ever takes effect when `Craft::$app->getConfig()->getGeneral()->devMode`
     * is ALSO true — checked again at the point of use
     * (`_privateUrlBypassActive()`), not cached here, so this can never be
     * live in production even if the config value is accidentally left on.
     * See docs/assets.md.
     *
     * @param bool $allow
     * @return void
     */
    public function setAllowPrivateAssetUrls(bool $allow): void
    {
        $this->_allowPrivateAssetUrls = $allow;
    }

    /**
     * Sets the download size cap for video files — `maxVideoBytes` in
     * config/contentiq.php (default 200 MiB). Applies only to filenames with a
     * video extension (see `VIDEO_EXTENSIONS`); images keep the 25 MiB cap.
     * Values below 1 fall back to the default.
     *
     * @param int $bytes
     * @return void
     */
    public function setMaxVideoBytes(int $bytes): void
    {
        $this->_maxVideoBytes = $bytes > 0 ? $bytes : self::DEFAULT_MAX_VIDEO_BYTES;
    }

    /**
     * Resets cached volume/folder/relocation/private-URL-bypass state. Call
     * between import runs if needed.
     *
     * @return void
     */
    public function reset(): void
    {
        $this->_volume                   = null;
        $this->_folder                   = null;
        $this->_folderPath               = null;
        $this->_relocate                 = false;
        $this->_legacyFolderPath         = null;
        $this->_protectedFolderIds       = [];
        $this->_galleryFolderIds         = [];
        $this->_listedPlaces             = [];
        $this->_frozenFolderIds          = [];
        $this->_keptFromGalleries        = [];
        $this->_diverted                 = [];
        $this->_ownEntryId               = null;
        $this->_filedFolderIds           = [];
        $this->_reportedFailures         = [];
        $this->_pageTitles               = [];
        // The run's pages stay: the Globals step resets in the middle of a run.
        $this->_lockedGalleries          = null;
        $this->_documentVolume           = null;
        $this->_documentFolder           = null;
        $this->_documentRelocate         = false;
        $this->_documentLegacyFolderPath = null;
        $this->_allowPrivateAssetUrls    = false;
        $this->_maxVideoBytes            = self::DEFAULT_MAX_VIDEO_BYTES;
        $this->_privateUrlBypassLogged   = false;

        ContentIQImporter::$plugin->assetRekey->forgetFingerprints();
    }

    /**
     * Moves old copies of replaced files out of this page's gallery folders
     * (the protected set) into a `Replaced` sub-folder of each: a folder-mode
     * gallery lists every file directly in its folder, so the old copy would
     * show beside the new one. Only once the key's current copy is in the
     * folder, or this page's file list puts the key elsewhere and its current
     * copy exists, so a failed download leaves the old picture showing. A folder
     * this page files into that any other gallery shows is treated the same,
     * once the current copy is in it. Call once, after the last of the page's files is imported. A dry run moves
     * nothing.
     *
     * @param bool $dryRun
     * @return string[] Warnings for the page's report.
     */
    public function moveReplacedFromProtectedFolders(bool $dryRun): array
    {
        if ($dryRun || $this->_volume === null) {
            return [];
        }

        $warnings = [];
        $failed   = false;
        $blocked  = [];
        $shown    = [];  // whose gallery ('this', 'another') => locked pages showing its Replaced folder

        foreach (array_unique(array_merge($this->_protectedFolderIds, array_keys($this->_filedFolderIds))) as $folderId) {
            $own = in_array($folderId, $this->_protectedFolderIds, true);

            try {
                $rows       = $this->_folderRows($folderId);
                $elementIds = AssetFingerprint::replacedElementIds($rows, $own ? $this->_listedElsewhere($folderId, $rows) : []);

                if ($elementIds === []) {
                    continue;
                }

                // A locked page's gallery shows it too: nothing leaves.
                $lock = $this->_galleryLock((int)$folderId);

                // Not this page's gallery: only if another shows it and may change.
                if (!$own && ($lock !== null || !isset($this->_lockedGalleries[$folderId]))) {
                    continue;
                }

                if ($lock !== null) {
                    $blocked[$lock] = array_merge($blocked[$lock] ?? [], $this->_lockingOwners((int)$folderId));
                    continue;
                }

                $folder   = Craft::$app->getAssets()->getFolderById($folderId);
                $replaced = $this->_resolveFolderByPath($this->_volume, rtrim($folder->path, '/') . '/Replaced', false);

                // Nor may one enter a folder that a locked page's gallery shows.
                if ($this->_galleryLock((int)$replaced->id) !== null) {
                    $whose         = $own ? 'this' : 'another';
                    $shown[$whose] = array_merge($shown[$whose] ?? [], $this->_lockingOwners((int)$replaced->id));
                    continue;
                }
            } catch (Throwable $e) {
                Craft::warning("ContentIQImporter: could not move replaced files out of folder #{$folderId}: " . $e->getMessage(), __METHOD__);
                $failed = true;
                continue;
            }

            // Each on its own: one that fails must not keep the rest showing.
            foreach ($elementIds as $elementId) {
                try {
                    $asset = Asset::find()->id($elementId)->one();

                    if ($asset === null) {
                        continue;
                    }

                    // An earlier replacement may already be there under this name.
                    $asset->avoidFilenameConflicts = true;
                    $move = $this->_moveAsset($asset, $replaced);

                    $failed = $failed || !$move['relocated'];

                    if ($move['warning'] !== null) {
                        $warnings[] = $move['warning'];
                    }
                } catch (Throwable $e) {
                    Craft::warning("ContentIQImporter: could not move replaced asset #{$elementId}: " . $e->getMessage(), __METHOD__);
                    $failed = true;
                }
            }
        }

        if ($failed) {
            $warnings[] = 'Couldn’t move an old file to its Replaced folder, so a gallery may show both the old and new versions.';
        }

        if (isset($blocked['locked'])) {
            $owners     = array_values(array_unique($blocked['locked']));
            $warnings[] = 'An old file stayed in this page’s gallery folder because ' . $this->_lockedPagesShow($owners, 'that folder', too: true) . ' ' . $this->_unlockThem($owners) . ', then sync this one again.';
        }

        foreach ($shown as $whose => $lockedOwners) {
            $owners     = array_values(array_unique($lockedOwners));
            $warnings[] = "An old file stayed in {$whose} page’s gallery folder because " . $this->_lockedPagesShow($owners, 'its Replaced folder') . ' ' . $this->_unlockThem($owners) . ', then sync this one again.';
        }

        return array_values(array_unique(array_merge(
            $warnings,
            isset($blocked['unknown']) ? [self::UNCHECKED_GALLERY] : [],
            $this->folderWarnings(),
        )));
    }

    /**
     * What a locked page's gallery kept out of this page's gallery, or out of
     * the folder it belongs in, since prepare().
     *
     * @return string[] Warnings for the page's report.
     */
    public function folderWarnings(): array
    {
        $warnings = [];
        $kept     = array_count_values(array_column($this->_keptFromGalleries, 0));

        if ($n = $kept['locked'] ?? 0) {
            $owners = array_merge(...array_column($this->_keptFromGalleries, 1));
            $owners = array_values(array_unique($owners));

            $warnings[] = ($n === 1 ? '1 image isn’t' : "{$n} images aren’t") . ' in this page’s gallery because '
                . $this->_lockedPagesShow($owners, $n === 1 ? 'it' : 'them') . ' ' . $this->_unlockThem($owners) . ', then sync this one again.';
        }

        if (isset($kept['unknown'])) {
            $warnings[] = self::UNCHECKED_GALLERY;
        }

        foreach (['locked', 'unknown'] as $reason) {
            $files = array_filter($this->_diverted, static fn (array $file): bool => $file[0] === $reason);

            if ($files === []) {
                continue;
            }

            $n       = count($files);
            $movable = in_array(true, array_column($files, 1), true);
            // Folders are counted, not files: several often belong in one.
            $several = count(array_unique(array_column($files, 3))) > 1;
            $start   = ($n === 1 ? '1 file isn’t in its ' : "{$n} files aren’t in their ") . 'usual folder' . ($several ? 's' : '');

            if ($reason === 'unknown') {
                $warnings[] = $start . ' because locked galleries couldn’t be checked.'
                    . ($movable ? ($n === 1 ? ' Sync again to move it.' : ' Sync again to move them.') : '');

                continue;
            }

            $owners = array_values(array_unique(array_merge(...array_column($files, 2))));

            $warnings[] = "{$start} because " . $this->_lockedPagesShow($owners, $several ? 'those folders' : 'that folder')
                . ($movable ? ' ' . $this->_unlockThem($owners) . ', then sync this one again.' : '');
        }

        return $warnings;
    }

    // Private Methods
    // =========================================================================

    /**
     * Why nothing may enter or leave a folder: a gallery on a locked page shows
     * it ('locked'), or the galleries couldn't be read ('unknown', so that
     * nothing is moved). Null when it is free.
     *
     * @param int $folderId
     * @return string|null
     */
    private function _galleryLock(int $folderId): ?string
    {
        if ($this->_lockedGalleries === null) {
            try {
                $this->_lockedGalleries = $this->_readLockedGalleries();
            } catch (Throwable $e) {
                Craft::warning('ContentIQImporter: could not read the galleries on locked pages, so no files are being moved: ' . $e->getMessage(), __METHOD__);
                $this->_lockedGalleries = false;
            }
        }

        if ($this->_lockedGalleries === false) {
            return 'unknown';
        }

        return $this->_lockingOwners($folderId) === [] ? null : 'locked';
    }

    /**
     * The locked pages whose galleries show a folder. Call after
     * _galleryLock(), which reads them.
     *
     * @return int[]
     */
    private function _lockingOwners(int $folderId): array
    {
        $owners = [];

        foreach ($this->_lockedGalleries ? $this->_lockedGalleries[$folderId] ?? [] : [] as $ownerId => $locked) {
            if (isset($this->_runEntryIds[$ownerId]) || $ownerId === $this->_ownEntryId) {
                continue;
            }

            if ($locked || isset($this->_heldEntryIds[$ownerId])) {
                $owners[] = $ownerId;
            }
        }

        return $owners;
    }

    /**
     * “a gallery on the locked page “About” shows it.” and its plural. Without
     * titles to give, “a locked page’s gallery shows it.”
     *
     * @param int[]  $ownerIds
     * @param string $what     What the gallery shows.
     * @param bool   $too      This page's gallery shows it as well.
     */
    private function _lockedPagesShow(array $ownerIds, string $what, bool $too = false): string
    {
        $one   = count($ownerIds) < 2;
        $names = $this->_pageNames($ownerIds);
        $what .= $too ? ' too' : '';

        if ($names === null) {
            return $one ? "a locked page’s gallery shows {$what}." : "locked pages’ galleries show {$what}.";
        }

        return $one
            ? "a gallery on the locked page {$names} shows {$what}."
            : "galleries on the locked pages {$names} show {$what}.";
    }

    /**
     * @param int[] $ownerIds
     */
    private function _unlockThem(array $ownerIds): string
    {
        return count($ownerIds) < 2 ? 'Unlock that page' : 'Unlock those pages';
    }

    /**
     * One title, two, or the first “and N others”. Null when they can't be
     * had: naming a page must never fail a sync.
     *
     * @param int[] $entryIds
     */
    private function _pageNames(array $entryIds): ?string
    {
        if ($entryIds === []) {
            return null;
        }

        sort($entryIds);

        try {
            $missing = array_values(array_diff($entryIds, array_keys($this->_pageTitles)));

            if ($missing !== []) {
                foreach (Entry::find()->id($missing)->status(null)->site('*')->unique()->all() as $entry) {
                    $this->_pageTitles[(int)$entry->id] = trim((string)$entry->title);
                }
            }
        } catch (Throwable $e) {
            Craft::warning('ContentIQImporter: could not read locked pages’ titles: ' . $e->getMessage(), __METHOD__);

            return null;
        }

        $names = [];

        foreach ($entryIds as $id) {
            if (!isset($this->_pageTitles[$id])) {
                return null;
            }

            $names[] = '“' . ($this->_pageTitles[$id] !== '' ? $this->_pageTitles[$id] : 'Untitled') . '”';
        }

        return match (count($names)) {
            1 => $names[0],
            2 => "{$names[0]} and {$names[1]}",
            default => "{$names[0]} and " . (count($names) - 1) . ' others',
        };
    }

    /**
     * The folders shown by every gallery on a live page. A draft's or
     * revision's copy of a block counts for nothing: the query only leaves
     * those out when it is given an owner, so they are dropped here.
     *
     * @return array<int, array<int, bool>> See `$_lockedGalleries`.
     */
    private function _readLockedGalleries(): array
    {
        $mapping = $this->getGalleryMapping();

        if ($mapping === null) {
            return [];
        }

        $blocks = Entry::find()->type($mapping['type'])->status(null)->site('*')->unique()->all();

        $live = array_flip(array_map('intval', (new Query())
            ->select(['id'])
            ->from('{{%elements}}')
            ->where([
                'id'          => array_values(array_unique(array_map(static fn ($block): int => (int)$block->getPrimaryOwnerId(), $blocks))),
                'draftId'     => null,
                'revisionId'  => null,
                'dateDeleted' => null,
            ])
            ->column()));

        $locked = [];

        foreach ((new Query())->select(['element_id', 'locked'])->from('{{%contentiq_entry_syncs}}')->all() as $row) {
            $locked[(int)$row['element_id']] = (bool)$row['locked'];
        }

        $folders = [];
        $shown   = array_filter($blocks, static fn ($block): bool => isset($live[(int)$block->getPrimaryOwnerId()]));

        foreach ($this->_galleryFolderOwners($shown, $mapping) as $folderId => $ownerIds) {
            foreach ($ownerIds as $ownerId) {
                $folders[$folderId][$ownerId] = $locked[$ownerId] ?? false;
            }
        }

        return $folders;
    }

    /**
     * The folders that gallery blocks in "folders" mode show, each with the
     * pages showing it.
     *
     * @param iterable $blocks
     * @param array    $mapping From getGalleryMapping().
     * @return array<int, int[]>
     */
    private function _galleryFolderOwners(iterable $blocks, array $mapping): array
    {
        $folders = [];
        $uids    = [];

        foreach ($blocks as $block) {
            // The values as stored: getFieldValue() would look each folder up on its own.
            $fields = $block->getBehavior('customFields');

            if ((string)($fields->{$mapping['source']} ?? '') !== 'folders') {
                continue;
            }

            $folder = $fields->{$mapping['folder']} ?? null;

            if (is_object($folder)) {
                $folders[(int)$folder->id][] = (int)$block->getPrimaryOwnerId();
            } elseif (is_string($folder) && $folder !== '') {
                $uids[$folder][] = (int)$block->getPrimaryOwnerId();
            }
        }

        if ($uids !== []) {
            $found = (new Query())
                ->select(['id', 'uid'])
                ->from('{{%volumefolders}}')
                ->where(['uid' => array_map('strval', array_keys($uids))])
                ->all();

            foreach ($found as $row) {
                $folders[(int)$row['id']] = array_merge($folders[(int)$row['id']] ?? [], $uids[$row['uid']]);
            }
        }

        return $folders;
    }

    /**
     * Where a download goes when the folder meant for it may take nothing: the
     * page's own folder, else a "New files" folder inside the one meant, which
     * no gallery of that folder shows. The page's fields still get the file.
     *
     * @param Volume            $volume
     * @param VolumeFolder      $meant
     * @param VolumeFolder|null $pageFolder
     * @return VolumeFolder
     */
    private function _safeFolder(Volume $volume, VolumeFolder $meant, ?VolumeFolder $pageFolder): VolumeFolder
    {
        $taken = fn (VolumeFolder $folder): ?string => in_array((int)$folder->id, $this->_frozenFolderIds, true)
            ? 'locked'
            : $this->_galleryLock((int)$folder->id);

        if ($pageFolder !== null && $pageFolder->id !== $meant->id && $taken($pageFolder) === null) {
            return $pageFolder;
        }

        $path = rtrim((string)$meant->path, '/');

        do {
            $path   = ltrim($path . '/New files', '/');
            $folder = $this->_resolveFolderByPath($volume, $path, false);
            // 'unknown' would answer for every folder, so one level is enough.
        } while (!in_array($taken($folder), [null, 'unknown'], true));

        return $folder;
    }

    /**
     * A file of this name already in a locked page's gallery folder, with no
     * row of its own: it is there, so it isn't counted as one not added. An
     * older one that may not be taken for the key's current file doesn't count.
     * Nothing is written.
     *
     * @return int|null
     */
    private function _sameNameAssetId(string $assetKey, Volume $volume, VolumeFolder $folder, string $filename, bool $dryRun): ?int
    {
        $asset = Asset::find()
            ->volumeId($volume->id)
            ->folderId($folder->id)
            ->filename(Db::escapeParam($filename))
            ->trashed(false)
            ->one();

        if ($asset === null || $this->_isClaimedByKeyMapping($asset->id)) {
            return null;
        }

        $fingerprint = $assetKey === '' || $dryRun ? null : ContentIQImporter::$plugin->assetRekey->fingerprintFor($assetKey);

        return $fingerprint === null || AssetFingerprint::mayAdopt($asset->dateCreated, $fingerprint) ? (int)$asset->id : null;
    }

    /**
     * The report line for a file that should have moved and didn't, or null.
     *
     * @param array $relocation _relocateIfNeeded()'s return.
     */
    private function _moveWarning(Asset $asset, VolumeFolder $target, array $relocation, bool $unfiled, bool $intoGallery, string $filename): ?string
    {
        // Moved, already there, or left in this page's own gallery on purpose.
        if ($relocation['relocated'] || !empty($relocation['kept']) || (int)$asset->folderId === (int)$target->id) {
            return $relocation['warning'];
        }

        $blocked = $relocation['blocked'] ?? null;

        if (!$unfiled) {
            if ($blocked !== null && !empty($relocation['into'])) {
                $this->_diverted[$asset->id] = [$blocked, true, $relocation['owners'] ?? [], (int)$target->id];
            }

            return match (true) {
                $blocked !== null => $relocation['warning'],
                $intoGallery => "“{$filename}” couldn’t be moved into this page’s gallery folder.",
                default => "“{$filename}” couldn’t be moved to its folder.",
            };
        }

        $again = 'then sync with “Also import Unsorted files” ticked.';
        $into  = !empty($relocation['into']);

        $owners = $relocation['owners'] ?? [];

        return match ($blocked) {
            'locked' => "“{$filename}” wasn’t moved because " . $this->_lockedPagesShow($owners, $into ? 'the folder it belongs in' : 'it') . ' ' . $this->_unlockThem($owners) . ", {$again}",
            'unknown' => "“{$filename}” wasn’t moved because locked galleries couldn’t be checked. Sync again with “Also import Unsorted files” ticked.",
            default => "“{$filename}” couldn’t be moved to its folder.",
        };
    }

    /**
     * The asset a key already has where it would be filed, so that reusing it
     * changes no folder.
     *
     * @param string   $assetKey
     * @param int|null $folderId The folder it would be moved to; null when it is reused wherever it is.
     * @return int|null
     */
    private function _placedAssetId(string $assetKey, ?int $folderId): ?int
    {
        if ($assetKey === '') {
            return null;
        }

        $row = (new Query())
            ->select(['id', 'element_id'])
            ->from('{{%contentiq_asset_syncs}}')
            ->where(['image_key' => $assetKey])
            ->one();
        $asset = $row ? Asset::find()->id((int)$row['element_id'])->one() : null;

        if ($asset === null || ($folderId !== null && (int)$asset->folderId !== $folderId)) {
            return null;
        }

        $rowIds = array_map('intval', (new Query())
            ->select(['id'])
            ->from('{{%contentiq_asset_syncs}}')
            ->where(['element_id' => $asset->id])
            ->column());

        return $this->_isOldestMappingOwner((int)$row['id'], $rowIds) ? (int)$asset->id : null;
    }

    /**
     * The sync rows of the live assets directly in a folder.
     *
     * @param int $folderId
     * @return array `{id, element_id, image_key}`
     */
    private function _folderRows(int $folderId): array
    {
        return (new Query())
            ->select(['s.id', 's.element_id', 's.image_key'])
            ->from(['s' => '{{%contentiq_asset_syncs}}'])
            ->innerJoin(['a' => '{{%assets}}'], '[[a.id]] = [[s.element_id]]')
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[s.element_id]]')
            // A trashed copy isn't in the folder any more.
            ->where(['a.folderId' => $folderId, 'e.dateDeleted' => null])
            ->all();
    }

    /**
     * The keys this page's file list puts somewhere other than a folder, that
     * have a copy of their own in the folder set aside and a live current one.
     * A current copy merely existing is not enough: another page may have
     * fetched it, and a locked page's gallery would be left empty.
     *
     * @param int   $folderId
     * @param array $rows     The folder's rows.
     * @return string[]
     */
    private function _listedElsewhere(int $folderId, array $rows): array
    {
        $keys = [];

        foreach ($this->_listedPlaces as $key => $places) {
            $key = (string)$key;

            if (in_array($folderId, $places, true)
                || array_filter($rows, static fn (array $row): bool => AssetFingerprint::isAsideCopy($row, $key)) === []
            ) {
                continue;
            }

            $current = (new Query())
                ->select(['s.image_key'])
                ->from(['s' => '{{%contentiq_asset_syncs}}'])
                ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[s.element_id]]')
                ->where(['s.image_key' => $key, 'e.dateDeleted' => null])
                ->one();

            // Exact: a case-insensitive database would answer for another file.
            if ($current !== null && $current !== false && (string)$current['image_key'] === $key) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * The gallery folder of this page that holds the set-aside copy of a key,
     * or null. A picture a block also uses isn't in the page's file list, so
     * without this its new copy would land in the page's own folder and the
     * gallery would keep the old one.
     *
     * @param string $assetKey
     * @return VolumeFolder|null
     */
    private function _galleryFolderHolding(string $assetKey): ?VolumeFolder
    {
        foreach ($this->_protectedFolderIds as $folderId) {
            if ($this->_holdsAsideCopy($folderId, $assetKey)) {
                return Craft::$app->getAssets()->getFolderById($folderId);
            }
        }

        return null;
    }

    /**
     * Whether a folder holds the set-aside copy of a key, which the new copy
     * joining it will usually share a name with.
     */
    private function _holdsAsideCopy(int $folderId, string $assetKey): bool
    {
        if ($assetKey === '') {
            return false;
        }

        try {
            foreach ($this->_folderRows($folderId) as $row) {
                if (AssetFingerprint::isAsideCopy($row, $assetKey)) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            Craft::warning("ContentIQImporter: could not look for a replaced file in folder #{$folderId}: " . $e->getMessage(), __METHOD__);
        }

        return false;
    }

    /**
     * Resolves a volume by handle and its target folder by path — the shared
     * guts of `prepare()`/`prepareDocuments()`. Dry-run resolves read-only
     * (`findFolder()` — never creates the folder record, a not-yet-existing
     * folder resolves to null); a real run ensures the folder record exists
     * via `ensureFolderByFullPathAndVolume()`.
     *
     * @param string $volumeHandle
     * @param string $folderPath
     * @param bool   $dryRun
     * @param string $configKeyLabel The config/contentiq.php key to name in the exception
     *                                message ('assetVolume' or 'documentVolume').
     * @return array{0: Volume|null, 1: VolumeFolder|null}
     * @throws Exception if the volume handle cannot be resolved (non-dry-run only).
     */
    private function _resolveVolumeAndFolder(string $volumeHandle, string $folderPath, bool $dryRun, string $configKeyLabel): array
    {
        $volume = Craft::$app->getVolumes()->getVolumeByHandle($volumeHandle);

        if ($volume === null) {
            if ($dryRun) {
                // Dry-run must not throw on a misconfigured volume — leave unresolved.
                return [null, null];
            }

            throw new Exception("Asset volume '{$volumeHandle}' not found. Check the '{$configKeyLabel}' key in config/contentiq.php.");
        }

        if ($dryRun) {
            // Read-only resolve: never create the folder record on a dry run. A
            // not-yet-existing folder resolves to null (nothing to reuse).
            $folder = Craft::$app->getAssets()->findFolder([
                'volumeId' => $volume->id,
                'path'     => $folderPath === '' ? '' : rtrim($folderPath, '/') . '/',
            ]);

            return [$volume, $folder];
        }

        $folder = Craft::$app->getAssets()->ensureFolderByFullPathAndVolume(
            $folderPath,
            $volume,
            true, // justRecord — volume handles physical dir creation on save
        );

        return [$volume, $folder];
    }

    /**
     * Resolves a VolumeFolder for an already-resolved volume by full path —
     * used for a per-item `$folderPathOverride` (a ContentIQ per-page asset
     * sub-folder) and for the legacy flat-strategy fallback folder in Step B.
     * Same dry-run/real-run split as `_resolveVolumeAndFolder()`, but never
     * throws — an unresolvable override folder just means nothing to target
     * (the caller's own null-checks handle it the same as an unprepared volume).
     *
     * @param Volume $volume
     * @param string $path
     * @param bool   $dryRun
     * @return VolumeFolder|null
     */
    private function _resolveFolderByPath(Volume $volume, string $path, bool $dryRun): ?VolumeFolder
    {
        if ($dryRun) {
            return Craft::$app->getAssets()->findFolder([
                'volumeId' => $volume->id,
                'path'     => $path === '' ? '' : rtrim($path, '/') . '/',
            ]);
        }

        return Craft::$app->getAssets()->ensureFolderByFullPathAndVolume($path, $volume, true);
    }

    /**
     * Moves a reused asset into the target folder when it currently sits
     * somewhere else — the 'sitemap' `assetFolderStrategy`'s relocation
     * behaviour (docs/assets.md). A no-op (`relocated: false`, no move
     * attempted) when `$relocate` is off, on a dry run (relocation never
     * happens on a preview), the asset is already in the target folder, OR
     * (R9, Image Gallery folder mode) the asset's current or target folder is
     * one a locked page's gallery shows (`blocked`), or the current one is in this
     * run's protected set (`$_protectedFolderIds`) — see
     * `setProtectedFolderIds()`. The protected-folder check is an ADDITIONAL
     * early-return alongside the existing ones, not a replacement for any of
     * them: legacy root relocation and the normal ContentiQ-folder sub-level
     * moves are unaffected for every asset outside that set.
     *
     * `moveAsset()` → `Asset::_relocateFile()` → (same-volume move)
     * `craft\fs\Local::renameFile()` calls PHP's `@rename()` and never
     * checks its return value — a missing source file on disk makes the
     * physical move silently no-op while the DB `folderId`/`filename`
     * update (and `saveElement()`'s own success) proceed exactly as if the
     * file really had moved. No exception, no validation error — this
     * plugin has no way to detect that AFTER the fact, so the source file's
     * existence is checked BEFORE calling `moveAsset()` and surfaced as a
     * `warning` string when missing. The move is still counted `relocated`
     * either way (it genuinely did succeed, by Craft's own definition — the
     * DB now correctly reflects this asset's folder) — this is a visibility
     * fix, not a behaviour change to what "relocated" means.
     *
     * @param Asset        $asset
     * @param VolumeFolder $targetFolder
     * @param bool         $relocate
     * @param bool         $dryRun
     * @return array{relocated: bool, warning: string|null, blocked?: string, into?: bool, kept?: bool}
     *   `blocked` is a _galleryLock() reason; `into` says it is the target's.
     *   `kept` = left in this page's own gallery or frozen folder on purpose.
     */
    private function _relocateIfNeeded(Asset $asset, VolumeFolder $targetFolder, bool $relocate, bool $dryRun): array
    {
        if (!$relocate || $dryRun || (int)$asset->folderId === $targetFolder->id) {
            return ['relocated' => false, 'warning' => null];
        }

        // R9 — a block image (hero/card/text_and_media) that already sits
        // inside a page's Image Gallery folder-mode folder must stay there:
        // Craft references the gallery's images by folder membership
        // (craft.assets().folderId(...) in the entry template), and moving
        // one out would silently shrink the gallery even though the block
        // field itself still points at the right asset. See docs/assets.md
        // (Image Gallery → R9) and ImportService's protected-folder-set
        // computation.
        if (in_array((int)$asset->folderId, $this->_protectedFolderIds, true)
            || in_array((int)$asset->folderId, $this->_frozenFolderIds, true)
        ) {
            return ['relocated' => false, 'warning' => null, 'kept' => true];
        }

        // A locked page's gallery keeps what it shows, whoever is syncing.
        $from = $this->_galleryLock((int)$asset->folderId);

        if ($from !== null) {
            $owners = $this->_lockingOwners((int)$asset->folderId);

            if (in_array((int)$targetFolder->id, $this->_galleryFolderIds, true)) {
                $this->_keptFromGalleries[(int)$asset->id] = [$from, $owners];
            }

            return ['relocated' => false, 'warning' => null, 'blocked' => $from, 'into' => false, 'owners' => $owners];
        }

        // And takes nothing in.
        $into = $this->_galleryLock((int)$targetFolder->id);

        if ($into !== null) {
            return ['relocated' => false, 'warning' => null, 'blocked' => $into, 'into' => true, 'owners' => $this->_lockingOwners((int)$targetFolder->id)];
        }

        return $this->_moveAsset($asset, $targetFolder);
    }

    /**
     * The move itself, with `_relocateIfNeeded()`'s missing-file check.
     *
     * @param Asset        $asset
     * @param VolumeFolder $targetFolder
     * @return array{relocated: bool, warning: string|null}
     */
    private function _moveAsset(Asset $asset, VolumeFolder $targetFolder): array
    {
        // Checked before the move — moveAsset() below changes $asset's own
        // folderId/path properties, so this must read the CURRENT (old)
        // location first. A check failure (e.g. an exotic Fs adapter that
        // throws) must not block the move over an inability to confirm —
        // treat "can't tell" the same as "exists".
        $sourceExists = true;

        try {
            $sourceExists = $asset->getVolume()->fileExists($asset->getPath());
        } catch (Throwable $e) {
            Craft::warning("Could not confirm asset #{$asset->id}'s source file exists before relocating: " . $e->getMessage(), __METHOD__);
        }

        $moved = Craft::$app->getAssets()->moveAsset($asset, $targetFolder);

        if (!$moved) {
            Craft::warning(
                "Could not relocate asset #{$asset->id} to folder #{$targetFolder->id}: " . implode(', ', $asset->getFirstErrors()),
                __METHOD__,
            );

            return ['relocated' => false, 'warning' => null];
        }

        $warning = $sourceExists
            ? null
            : "Asset #{$asset->id} (\"{$asset->getFilename()}\") was relocated in the database, but its physical file was not found at its previous location — the file itself was not moved. Check the volume's filesystem.";

        return ['relocated' => true, 'warning' => $warning];
    }

    /**
     * Shared implementation behind `importFromField()` (images) and
     * `importFile()` (documents) — same idempotency (Step A key lookup, Step
     * B filename lookup with a sitemap-strategy legacy-folder fallback),
     * relocation, download, and key-mapping logic; only the target
     * volume/folder pair, the legacy fallback, and whether alt text applies
     * differ between the two.
     *
     * @param array|null  $item               Raw image/file object from ContentIQ JSON.
     * @param bool        $dryRun
     * @param bool        $isImage            True for `importFromField()`, false for `importFile()` —
     *                                        selects the images vs documents target/relocate/legacy state.
     * @param string|null $folderPathOverride Full folder path to target instead of the
     *                                        cached page folder (a per-item ContentIQ sub-folder).
     * @param int|null    $maxBytes           Per-call download cap override, threaded to `_download()`.
     * @param bool        $keepInPlace        See `importFile()` — never relocate an existing asset.
     * @param bool        $unfiled            See `importUnfiled()`.
     * @return array{id: int|null, filename: string, reused: bool, relocated: bool, warning: string|null}|null
     */
    private function _importAsset(?array $item, bool $dryRun, bool $isImage, ?string $folderPathOverride = null, ?int $maxBytes = null, bool $keepInPlace = false, bool $unfiled = false): ?array
    {
        if (empty($item['url'])) {
            return null;
        }

        $url      = $item['url'];
        $assetKey = (string)($item['key'] ?? '');
        $filename = $this->_targetFilename($item);

        if ($filename === '') {
            Craft::warning("Could not determine filename from asset field: " . json_encode($item), __METHOD__);

            return null;
        }

        $volume     = $isImage ? $this->_volume : $this->_documentVolume;
        // keepInPlace (linked_assets[]): never relocate, and never go looking
        // in the legacy flat folder (that fallback exists only to relocate).
        // A page-less file (`12/_library/…`) is placed only by the Unsorted
        // pass, so the two can't move it back and forth: the page pass leaves
        // it where it first landed, and the Unsorted pass moves nothing else.
        $pageLess   = UnsortedFiles::isPageLessKey($assetKey);
        $relocate   = !$keepInPlace && ($isImage ? $this->_relocate : $this->_documentRelocate) && !$pageLess;
        $legacyPath = $keepInPlace ? null : ($isImage ? $this->_legacyFolderPath : $this->_documentLegacyFolderPath);

        if ($unfiled) {
            $relocate   = $pageLess;
            $legacyPath = null;
        }
        $targetFolder = $isImage ? $this->_folder : $this->_documentFolder;

        // Volume/folder may be unresolved on a dry run (missing volume, or a
        // folder that does not exist yet). Nothing can be reused — report a
        // would-be new import; a non-dry-run should never reach this (prepare
        // throws), but fail safe.
        if ($volume === null) {
            return $dryRun ? ['id' => null, 'filename' => $filename, 'reused' => false, 'relocated' => false, 'warning' => null] : null;
        }

        if ($folderPathOverride !== null) {
            $targetFolder = $this->_resolveFolderByPath($volume, $folderPathOverride, $dryRun);
        }

        if ($targetFolder === null) {
            return $dryRun ? ['id' => null, 'filename' => $filename, 'reused' => false, 'relocated' => false, 'warning' => null] : null;
        }

        // A block's picture follows its replaced copy into a gallery folder,
        // whether it is downloaded now or was fetched for another page first.
        // The gallery folders are only protected once the page's own files are
        // in, so those are never redirected.
        $galleryFolder = $isImage && $folderPathOverride === null && !$keepInPlace && !$unfiled && !$dryRun
            ? $this->_galleryFolderHolding($assetKey)
            : null;
        $targetFolder = $galleryFolder ?? $targetFolder;

        // A locked page's gallery folder takes nothing in. A file already
        // there is reused as usual.
        if (!$unfiled && in_array((int)$targetFolder->id, $this->_frozenFolderIds, true)) {
            $placed = $this->_placedAssetId($assetKey, $relocate ? (int)$targetFolder->id : null)
                ?? $this->_sameNameAssetId($assetKey, $volume, $targetFolder, $filename, $dryRun);

            return ['id' => $placed, 'filename' => $filename, 'reused' => $placed !== null, 'relocated' => false, 'warning' => null, 'held' => $placed === null];
        }

        if ($isImage && !$unfiled && !$keepInPlace && !$dryRun) {
            $this->_filedFolderIds[(int)$targetFolder->id] = true;
        }

        // Set when a Step A mapping is dropped as a self-heal (below) —
        // carried through to WHATEVER return path this call ends up taking
        // (Step B, legacy fallback, or a fresh download), since it explains
        // why a fresh/different asset is being resolved instead of the one
        // this key used to be mapped to.
        $itemWarning = null;

        // STEP A — key-first identity. The asset key is the upstream asset's
        // stable storage path ("{project_id}/{page_id}/{filename}") and is
        // globally unique, unlike the bare filename used below — two assets
        // from different pages/projects can share a filename but never a
        // key. A key already mapped to a still-live asset wins outright and
        // the download is skipped entirely — UNLESS that mapping is itself
        // untrustworthy: a product of the old filename-collapse bug means
        // several DIFFERENT keys can be mapped to the SAME element. Self-heal
        // rule: the OLDEST mapping row (lowest id) is deemed the rightful
        // owner and keeps the element (and is the only one relocation ever
        // runs for); every other key's row is dropped and falls through to
        // Step B/download as if it had never been mapped at all — see
        // _isOldestMappingOwner()/docs/assets.md.
        if ($assetKey !== '') {
            $mappingRow = (new Query())
                ->select(['id', 'element_id'])
                ->from('{{%contentiq_asset_syncs}}')
                ->where(['image_key' => $assetKey])
                ->one();

            if ($mappingRow !== null) {
                $mapped = Asset::find()->id((int)$mappingRow['element_id'])->one();

                if ($mapped !== null) {
                    $siblingRowIds = array_map('intval', (new Query())
                        ->select(['id'])
                        ->from('{{%contentiq_asset_syncs}}')
                        ->where(['element_id' => $mapped->id])
                        ->column());

                    if ($this->_isOldestMappingOwner((int)$mappingRow['id'], $siblingRowIds)) {
                        // The Unsorted pass never moves a file between
                        // volumes (a video the page put with the images).
                        $move = $relocate && (!$unfiled || (int)$mapped->volumeId === (int)$targetFolder->volumeId);

                        // The old copy it joins there often has its name.
                        if ($move && ($unfiled || $galleryFolder !== null || in_array((int)$targetFolder->id, $this->_galleryFolderIds, true)
                            || ((int)$mapped->folderId !== (int)$targetFolder->id && $this->_holdsAsideCopy((int)$targetFolder->id, $assetKey)))
                        ) {
                            $mapped->avoidFilenameConflicts = true;
                        }

                        $relocation = $this->_relocateIfNeeded($mapped, $targetFolder, $move, $dryRun);

                        if ($move && !$dryRun) {
                            $intoGallery = $galleryFolder !== null || in_array((int)$targetFolder->id, $this->_galleryFolderIds, true);
                            $relocation['warning'] = $this->_moveWarning($mapped, $targetFolder, $relocation, $unfiled, $intoGallery, $filename);
                        }

                        return [
                            'id'       => $mapped->id,
                            'filename' => $filename,
                            'reused'   => true,
                            'relocated' => $relocation['relocated'],
                            'warning'  => $relocation['warning'],
                        ];
                    }

                    // Not the owner — this key's mapping collapsed onto
                    // another ContentiQ asset's element. Drop it (real runs
                    // only) and fall through to Step B/download; never
                    // relocate on behalf of a non-owner.
                    if (!$dryRun) {
                        Craft::$app->getDb()->createCommand()
                            ->delete('{{%contentiq_asset_syncs}}', ['id' => $mappingRow['id']])
                            ->execute();
                    }

                    $otherKeyCount = count($siblingRowIds) - 1;
                    $itemWarning = "Key \"{$assetKey}\" shared a Craft asset with {$otherKeyCount} other ContentIQ key"
                        . ($otherKeyCount === 1 ? '' : 's') . ' — re-imported as its own asset.';

                    // Belt-and-braces: every caller now surfaces $itemWarning
                    // on its own report, but log it here too so the Craft log
                    // records the self-heal even for a caller that somehow
                    // still drops it.
                    Craft::warning("ContentIQImporter: {$itemWarning}", __METHOD__);
                } elseif (!$dryRun) {
                    // Stale mapping — the mapped asset was hard-deleted or
                    // trashed (default Asset::find() excludes trashed, so
                    // null here means exactly that). Clear it so a fresh
                    // mapping can be recorded below; a dry run must not
                    // write, so it simply falls through to the filename
                    // fallback for this preview.
                    Craft::$app->getDb()->createCommand()
                        ->delete('{{%contentiq_asset_syncs}}', ['id' => $mappingRow['id']])
                        ->execute();
                }
            }
        }

        // STEP B — filename fallback. Reuse if an asset with this filename
        // already exists in the target folder AND is not already claimed by
        // a DIFFERENT ContentIQ key (see _isClaimedByKeyMapping() — two
        // pages independently having their own, differently-keyed
        // "hero.jpg" is a common shape, not a duplicate of the same asset).
        // A claimed hit is treated as no match at all, falling through to a
        // fresh download below. This is how a key gets adopted on the first
        // post-upgrade sync too: an asset created before contentiq_asset_syncs
        // existed has no key mapping yet (unclaimed), so it's found here and
        // the mapping recorded below. Explicit trashed(false) (already the
        // query default) — a trashed element must never be reused.
        // Not for an Unsorted file: a same-named file here may be anyone's.
        $existing = $unfiled ? null : Asset::find()
            ->volumeId($volume->id)
            ->folderId($targetFolder->id)
            ->filename(Db::escapeParam($filename))
            ->trashed(false)
            ->one();

        if ($existing !== null && $this->_shouldReuseFilenameMatch($this->_isClaimedByKeyMapping($existing->id))
            && $this->_mayAdopt($assetKey, $existing, $dryRun)
        ) {
            if (!$dryRun && $assetKey !== '') {
                $this->_upsertAssetMap($assetKey, $existing->id);
            }

            return ['id' => $existing->id, 'filename' => $filename, 'reused' => true, 'relocated' => false, 'warning' => $itemWarning];
        }

        // STEP B (legacy fallback) — 'sitemap' strategy only. An asset synced
        // before the sitemap folder structure existed lives in the flat base
        // folder, not the newly-resolved page folder — check there too before
        // concluding nothing exists and re-downloading a duplicate. Same
        // claimed-by-another-key guard, same explicit trashed(false).
        if ($legacyPath !== null) {
            $legacyFolder = $this->_resolveFolderByPath($volume, $legacyPath, $dryRun);

            if ($legacyFolder !== null && $legacyFolder->id !== $targetFolder->id) {
                $legacyHit = Asset::find()
                    ->volumeId($volume->id)
                    ->folderId($legacyFolder->id)
                    ->filename(Db::escapeParam($filename))
                    ->trashed(false)
                    ->one();

                if ($legacyHit !== null && $this->_shouldReuseFilenameMatch($this->_isClaimedByKeyMapping($legacyHit->id))
                    && $this->_mayAdopt($assetKey, $legacyHit, $dryRun)
                ) {
                    if (!$dryRun && $assetKey !== '') {
                        $this->_upsertAssetMap($assetKey, $legacyHit->id);
                    }

                    $intoGallery = $galleryFolder !== null || in_array((int)$targetFolder->id, $this->_galleryFolderIds, true);

                    if ($intoGallery || $this->_holdsAsideCopy((int)$targetFolder->id, $assetKey)) {
                        $legacyHit->avoidFilenameConflicts = true;
                    }

                    $relocation = $this->_relocateIfNeeded($legacyHit, $targetFolder, $relocate, $dryRun);

                    if ($relocate && !$dryRun) {
                        $relocation['warning'] = $this->_moveWarning($legacyHit, $targetFolder, $relocation, false, $intoGallery, $filename);
                    }

                    // Both a Step A self-heal drop (this key's OWN prior
                    // mapping) and a relocation-time missing-file warning
                    // (the legacy hit's own physical file) can legitimately
                    // apply to the same item — join rather than drop one.
                    $warningParts = array_filter([$itemWarning, $relocation['warning']]);

                    return [
                        'id'       => $legacyHit->id,
                        'filename' => $filename,
                        'reused'   => true,
                        'relocated' => $relocation['relocated'],
                        'warning'  => $warningParts ? implode(' ', $warningParts) : null,
                    ];
                }
            }
        }

        if ($dryRun) {
            return ['id' => null, 'filename' => $filename, 'reused' => false, 'relocated' => false, 'warning' => $itemWarning];
        }

        // If the file exists on the volume but not in the DB (orphaned from a
        // previous partial import or manual DB cleanup), remove it so Craft's
        // "file already exists" validation does not block the save. A
        // filename claimed by another key is NOT an orphan (it has a live DB
        // record — just for a different asset) and is correctly left alone
        // here; _download() below handles that on-disk collision instead via
        // avoidFilenameConflicts.
        // A folder a locked page's gallery shows takes no download either.
        $lock = $this->_galleryLock((int)$targetFolder->id);

        // Galleries show images: when they can't be read, a document still goes in.
        if ($lock === 'unknown' && !$isImage) {
            $lock = null;
        }

        // Read before the target changes below: these pages are why.
        $owners = $lock === 'locked' ? $this->_lockingOwners((int)$targetFolder->id) : [];
        $wanted = (int)$targetFolder->id;

        if ($lock !== null) {
            // No field waits on a page-less file, so it is held and reported.
            if ($unfiled) {
                $this->_lastError = $lock === 'locked'
                    ? ucfirst($this->_lockedPagesShow($owners, 'its folder')) . ' ' . $this->_unlockThem($owners) . ', then sync with “Also import Unsorted files” ticked.'
                    : 'Locked galleries couldn’t be checked. Sync again with “Also import Unsorted files” ticked.';

                return null;
            }

            $targetFolder = $this->_safeFolder($volume, $targetFolder, $isImage ? $this->_folder : $this->_documentFolder);
        }

        $this->_deleteOrphanedFile($volume, $targetFolder, $filename);

        // Alt text only ever applies to images — files[] items have none.
        $alt = $isImage && isset($item['alt']) && $item['alt'] !== '' ? (string)$item['alt'] : null;

        $result = $this->_download($url, $filename, $volume, $targetFolder, $alt, $maxBytes, $unfiled ? $assetKey : null);

        if ($result === null) {
            return null;
        }

        $sha256 = $result['sha256'];
        unset($result['sha256']);

        if ($lock !== null) {
            $this->_diverted[$result['id']] = [$lock, $relocate, $owners, $wanted];
        }

        if ($assetKey !== '') {
            $this->_upsertAssetMap($assetKey, $result['id'], $sha256);
        }

        return $result + ['relocated' => false, 'warning' => $itemWarning];
    }

    /**
     * The name Craft would save a wire file under.
     */
    private function _targetFilename(array $item): string
    {
        // files[]/assets[] items carry an explicit `filename`; the older
        // {key, url, alt} block-image shape does not, so it still falls back
        // to deriving one from the key/url.
        $rawFilename = !empty($item['filename'])
            ? (string)$item['filename']
            : ($this->_filenameFromKey((string)($item['key'] ?? '')) ?: $this->_filenameFromUrl((string)($item['url'] ?? '')));

        // Sanitize the same way Craft does on save — spaces become hyphens, etc.
        return Assets::prepareAssetName($rawFilename);
    }

    /**
     * Deletes a file from the volume if it exists on the filesystem without a
     * corresponding asset DB record — LIVE OR TRASHED — for that filename
     * (a genuine orphan).
     *
     * This can happen when asset DB records are hard-deleted manually (e.g.
     * during testing) but the volume files are not removed. Craft's "file
     * already exists" validation would otherwise block creating a new asset
     * with the same name.
     *
     * Trashed assets must be spared: Craft soft-deletes into a restorable
     * trash, and the asset's physical file is what a restore brings back. If
     * this only checked live (non-trashed) assets — Craft's default
     * Asset::find() behaviour — a soft-deleted asset would look like "no DB
     * record" here and its file would be permanently wiped, breaking the
     * restore. Checking trashed rows too also spares an out-of-band editor
     * upload that happens to share this filename but isn't findable via the
     * volumeId/folderId/filename lookup for some other reason (e.g. it was
     * itself just trashed) from being deleted underneath the editor.
     *
     * @param Volume       $volume
     * @param VolumeFolder $folder
     * @param string       $filename
     * @return void
     */
    private function _deleteOrphanedFile(Volume $volume, VolumeFolder $folder, string $filename): void
    {
        try {
            $hasAssetRecord = Asset::find()
                ->volumeId($volume->id)
                ->folderId($folder->id)
                ->filename(Db::escapeParam($filename))
                ->trashed(null) // null = match both live and trashed rows.
                ->exists();

            if ($hasAssetRecord) {
                // Not an orphan — a DB record (live or trashed) owns this
                // file. Leave it alone.
                return;
            }

            $fs         = $volume->getFs();
            $folderPath = $folder->path ? rtrim($folder->path, '/') . '/' : '';
            $volumePath = $folderPath . $filename;

            if ($fs->fileExists($volumePath)) {
                $fs->deleteFile($volumePath);
                Craft::info("Deleted orphaned file from volume: {$volumePath}", __METHOD__);
            }
        } catch (Throwable $e) {
            Craft::warning("Could not check/delete orphaned file '{$filename}': " . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Whether a filename match may be taken for the file now at the key: an
     * older asset is likely the picture that was replaced. With no key, on a
     * dry run, or when ContentiQ says nothing readable about the key (an older
     * one, a failed request), it is adopted.
     *
     * @param string $assetKey
     * @param Asset  $asset
     * @param bool   $dryRun
     * @return bool
     */
    private function _mayAdopt(string $assetKey, Asset $asset, bool $dryRun): bool
    {
        if ($assetKey === '' || $dryRun) {
            return true;
        }

        $fingerprint = ContentIQImporter::$plugin->assetRekey->fingerprintFor($assetKey);

        if ($fingerprint === null || AssetFingerprint::mayAdopt($asset->dateCreated, $fingerprint)) {
            return true;
        }

        if (in_array((int)$asset->folderId, $this->_galleryFolderIds, true)) {
            $this->_setAsideRefused($assetKey, (int)$asset->id);
        }

        return false;
    }

    /**
     * Gives a refused file in a gallery folder a set-aside row, so it leaves
     * the gallery as any old copy does, on this sync or a later one. The row
     * also claims it, so it is written once. The key holds the row's own id:
     * inserted under a passing key, then renamed, in one transaction.
     *
     * @param string $assetKey
     * @param int    $elementId
     * @return void
     */
    private function _setAsideRefused(string $assetKey, int $elementId): void
    {
        $db          = Craft::$app->getDb();
        $transaction = null;

        try {
            $now         = Db::prepareDateForDb(new \DateTime());
            $passing     = "#refused-{$elementId}";
            $transaction = $db->beginTransaction();

            $db->createCommand()->insert('{{%contentiq_asset_syncs}}', [
                'image_key'   => $passing,
                'element_id'  => $elementId,
                'dateCreated' => $now,
                'dateUpdated' => $now,
            ])->execute();

            $rowId = (int)(new Query())
                ->select(['id'])
                ->from('{{%contentiq_asset_syncs}}')
                ->where(['image_key' => $passing])
                ->scalar();

            $db->createCommand()
                ->update('{{%contentiq_asset_syncs}}', ['image_key' => AssetFingerprint::asideKey($assetKey, $rowId)], ['id' => $rowId])
                ->execute();

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction?->rollBack();
            Craft::warning("ContentIQImporter: could not set aside asset #{$elementId}: " . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Whether a Craft asset is already claimed by a `contentiq_asset_syncs`
     * row — i.e. it's a DIFFERENT ContentiQ asset that merely happens to
     * share a filename with the one currently being resolved, not the same
     * asset. A Step B (filename) match against a claimed element must be
     * treated as no match at all, or two independent ContentiQ assets that
     * happen to share a filename (every page having its own "hero.jpg" is
     * the common shape) collapse onto a single Craft element — each
     * successive page's Step B reuse (and, under 'sitemap', its relocation)
     * steals the element out from under every earlier page that also
     * resolved to it, silently emptying their own folders.
     *
     * By the time Step B runs, STEP A has already ruled out a row existing
     * for the CURRENT key itself — a hit there returns directly above, and a
     * stale/trashed hit deletes the row before falling through — so ANY row
     * found here for `$elementId`, whatever its own `image_key`, necessarily
     * belongs to a different key. A read-only check (safe on a dry run).
     *
     * @param int $elementId
     * @return bool
     */
    private function _isClaimedByKeyMapping(int $elementId): bool
    {
        return (new Query())
            ->from('{{%contentiq_asset_syncs}}')
            ->where(['element_id' => $elementId])
            ->exists();
    }

    /**
     * The pure decision behind Step B's (and the legacy fallback's) reuse:
     * a filename match may be reused only when it is NOT already claimed by
     * a different ContentIQ key. Deliberately factored out of
     * `_isClaimedByKeyMapping()`'s DB lookup — which needs a live Craft
     * install and has no coverage in this plugin's Craft-free test harness
     * (see AGENTS.md's testing section) — so the actual collision-avoidance
     * DECISION this fixes (see the class docblock) has direct, isolated
     * test coverage independent of the DB query that feeds it; both Step B
     * call sites in `_importAsset()` share this one method.
     *
     * @param bool $isClaimedByAnotherKey `_isClaimedByKeyMapping()`'s result for the candidate element.
     * @return bool Whether the candidate should be reused.
     */
    private function _shouldReuseFilenameMatch(bool $isClaimedByAnotherKey): bool
    {
        return !$isClaimedByAnotherKey;
    }

    /**
     * The pure decision behind Step A's self-heal: given every
     * `contentiq_asset_syncs` row id sharing the SAME element (including the
     * current key's own row), is the current key's row the rightful owner?
     *
     * Rule: the OLDEST row (lowest id) keeps the element. Several different
     * keys mapped to one element is the old filename-collapse bug (fixed at
     * Step B, but pre-existing rows from before that fix still carry it) —
     * treating the oldest row as canonical is an arbitrary but STABLE
     * tie-break (every subsequent sync of every non-owner key converges on
     * the same answer, rather than whichever key happened to sync last
     * "winning" and the ownership drifting sync to sync).
     *
     * Deliberately pure (no DB dependency) so this decision — not the
     * `contentiq_asset_syncs` query that gathers `$allRowIdsForElement` —
     * has direct, isolated test coverage; see docs/assets.md.
     *
     * @param int   $currentRowId        The current key's own contentiq_asset_syncs row id.
     * @param int[] $allRowIdsForElement Every row id (including `$currentRowId`) mapped to this element.
     * @return bool Whether the current key's row is the owner.
     */
    private function _isOldestMappingOwner(int $currentRowId, array $allRowIdsForElement): bool
    {
        if (empty($allRowIdsForElement)) {
            // Defensive default — a row with no siblings at all (not even
            // itself) is trivially the owner; should never actually happen
            // since the caller always includes the row's own id.
            return true;
        }

        return $currentRowId === min($allRowIdsForElement);
    }

    /**
     * Upserts a contentiq_asset_syncs row (image key → element id).
     *
     * Called after every resolution path that ends in a resolved asset id —
     * a filename-fallback reuse (STEP B) or a freshly downloaded asset — so
     * the key becomes resolvable directly next time (STEP A). Not called for
     * a STEP A key-based reuse, since that mapping is already correct.
     *
     * @param string      $imageKey
     * @param int         $elementId
     * @param string|null $sha256    Of the bytes downloaded for this element. Null for an
     *                               adopted asset, whose source isn't known.
     * @return void
     */
    private function _upsertAssetMap(string $imageKey, int $elementId, ?string $sha256 = null): void
    {
        $now = Db::prepareDateForDb(new \DateTime());
        $db  = Craft::$app->getDb();

        // The record is of this element's download, so it is written (or
        // cleared) with every change of element. No column before `craft up`.
        $record = $db->columnExists('{{%contentiq_asset_syncs}}', 'source_sha256')
            ? ['source_sha256' => $sha256]
            : [];

        $exists = (new Query())
            ->from('{{%contentiq_asset_syncs}}')
            ->where(['image_key' => $imageKey])
            ->exists();

        if ($exists) {
            $values = ['element_id' => $elementId, 'dateUpdated' => $now] + $record;

            // A re-key note is about the element it was set for, and must not
            // outlive a change of it. Asked first, not caught: this can run
            // inside a transaction.
            if ($db->columnExists('{{%contentiq_asset_syncs}}', 'rekeyed_key')) {
                $values += ['rekeyed_key' => null, 'rekeyed_element_id' => null];
            }

            $db->createCommand()->update(
                '{{%contentiq_asset_syncs}}',
                $values,
                ['image_key' => $imageKey],
            )->execute();
            return;
        }

        $db->createCommand()->insert('{{%contentiq_asset_syncs}}', [
            'image_key'   => $imageKey,
            'element_id'  => $elementId,
            'dateCreated' => $now,
            'dateUpdated' => $now,
        ] + $record)->execute();
    }

    /**
     * Whether the `allowPrivateAssetUrls` dev-only SSRF-refusal bypass is
     * genuinely active right now: the config value is on (set via
     * `setAllowPrivateAssetUrls()`) AND Craft's own `devMode` general
     * config is on. Re-checking `devMode` here (rather than trusting a
     * value cached at config-resolution time) is deliberate — it's what
     * keeps this bypass inert in production even if `allowPrivateAssetUrls`
     * is accidentally left `true` in a committed `config/contentiq.php`.
     * See docs/assets.md.
     *
     * @return bool
     */
    private function _privateUrlBypassActive(): bool
    {
        return $this->_allowPrivateAssetUrls
            && (bool)(Craft::$app->getConfig()->getGeneral()->devMode ?? false);
    }

    /**
     * Logs a single warning per run when `_privateUrlBypassActive()` first
     * lets a private/loopback asset URL through — not once per asset, so a
     * whole local-dev sync doesn't spam the log with dozens of identical
     * lines.
     *
     * @return void
     */
    private function _logPrivateUrlBypassOnce(): void
    {
        if ($this->_privateUrlBypassLogged) {
            return;
        }

        $this->_privateUrlBypassLogged = true;

        Craft::warning(
            "ContentIQImporter: allowPrivateAssetUrls is ACTIVE for this run (devMode only) — private/loopback asset URLs are being downloaded without the public-host SSRF check. Dev-only; never active in production.",
            __METHOD__,
        );
    }

    /**
     * Downloads a remote URL to a temp file and imports it as a Craft asset.
     *
     * Returns the result array on success, null on any failure. Its `sha256`
     * is of the file as downloaded: Craft re-encodes pictures as it saves
     * them, so the saved asset must never be hashed instead.
     *
     * The alt text is only applied to newly created assets — existing assets
     * (reused by filename) are never touched, so editor-set alt text survives.
     *
     * `avoidFilenameConflicts` is on — a fresh download can legitimately land
     * on a filename another (differently-keyed) Craft asset already owns in
     * this same folder, now that Step B's claimed-by-another-key guard
     * refuses to reuse that element (see `_isClaimedByKeyMapping()`). Under
     * `'flat'`, where every page shares one folder, this is the normal case
     * for two pages' same-named uploads; Craft auto-suffixes the new file
     * (`hero_1.jpg`) instead of failing "a file with that name already
     * exists". The returned `filename` here stays the original, unsuffixed
     * one — harmless, since the asset's own `contentiq_asset_syncs` key
     * mapping (not the filename) is what makes it resolvable next sync.
     *
     * The `$maxBytes` cap is 25 MiB (`MAX_IMAGE_BYTES`), or `maxVideoBytes`
     * (default 200 MiB) when the filename has a video extension, in which
     * case the request timeout is also raised to 300s.
     *
     * The `$maxBytes` cap is enforced three times, cheapest/earliest first:
     * an `on_headers` callback rejects a declared `Content-Length` over the
     * cap before a single body byte streams to disk; a `progress` callback
     * rejects mid-transfer once bytes-so-far exceed the cap (the only guard
     * that catches a chunked response with no `Content-Length`); the
     * existing post-hoc `filesize()` check stays as belt and braces. All
     * three log the same "Downloaded file exceeds the N-byte limit" warning
     * and return null — the two in-transfer ones abort by throwing (curl
     * stops streaming immediately), which is unwound in the `catch` block
     * below to produce that identical warning text rather than a generic
     * "Exception importing image" one.
     *
     * @param string       $url
     * @param string       $filename
     * @param Volume       $volume Target volume (images or documents).
     * @param VolumeFolder $folder Target folder within `$volume`.
     * @param string|null  $alt    Alt text from the wire image object (new assets only).
     * @param int|null     $maxBytesOverride Per-call cap replacing the extension-based one (also
     *                                       selects the longer video timeout). Null = default rules.
     * @param string|null  $mapKey Key to record in the same transaction as the new asset.
     * @return array{id: int, filename: string, reused: false, sha256: string|null}|null
     */
    private function _download(string $url, string $filename, Volume $volume, VolumeFolder $folder, ?string $alt = null, ?int $maxBytesOverride = null, ?string $mapKey = null): ?array
    {
        // SSRF guard — $url comes from attacker-controllable uploaded/synced
        // JSON. Refuse anything that isn't a public http(s) host before making
        // any request (cloud metadata endpoints, internal services, etc.) —
        // UNLESS the dev-only allowPrivateAssetUrls bypass is active (see
        // _privateUrlBypassActive()/docs/assets.md), e.g. a local ContentiQ
        // instance on a loopback-resolving dev domain. Redirects stay
        // disabled, and the size cap/timeout below are unaffected either way.
        if (!UrlSafety::isPublicHttpUrl($url)) {
            if (!$this->_privateUrlBypassActive()) {
                Craft::warning("Refused to download image — not a public http(s) URL: $url", __METHOD__);
                $this->_lastError = 'Its download address isn’t allowed.';

                return null;
            }

            $this->_logPrivateUrlBypassOnce();
        }

        $tempPath = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . uniqid('contentiq_') . '_' . $filename;

        // Sane upper bound so a misbehaving/malicious endpoint streaming an
        // unbounded body doesn't get imported as an asset. Declared before
        // the request so the on_headers/progress callbacks below can also
        // enforce it during transfer, not just on the file that lands.
        $isVideo         = in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), self::VIDEO_EXTENSIONS, true);
        $maxBytes        = $maxBytesOverride ?? ($isVideo ? $this->_maxVideoBytes : self::MAX_IMAGE_BYTES);
        $oversizeMessage = "Downloaded file exceeds the {$maxBytes}-byte limit: $url";

        $transaction  = null;
        $limitMessage = 'It’s larger than the ' . round($maxBytes / (1024 * 1024)) . ' MB limit.';

        try {
            $response = Craft::createGuzzleClient()->request('GET', $url, [
                RequestOptions::SINK            => $tempPath,
                RequestOptions::TIMEOUT         => $isVideo || $maxBytesOverride !== null ? 300 : 30,
                // A public URL must not be able to 302 its way to an internal
                // one — never follow redirects on this request.
                RequestOptions::ALLOW_REDIRECTS => false,
                // Declared Content-Length over the cap — reject before a
                // single body byte streams to disk.
                RequestOptions::ON_HEADERS      => function ($headersResponse) use ($maxBytes, $oversizeMessage) {
                    $contentLength = $headersResponse->getHeaderLine('Content-Length');

                    if ($contentLength !== '' && (int) $contentLength > $maxBytes) {
                        throw new \RuntimeException($oversizeMessage);
                    }
                },
                // No (or an understated) Content-Length — catches a
                // chunked response by watching bytes actually received.
                RequestOptions::PROGRESS        => function ($downloadTotal, $downloadedBytes) use ($maxBytes, $oversizeMessage) {
                    if ($downloadedBytes > $maxBytes) {
                        throw new \RuntimeException($oversizeMessage);
                    }
                },
            ]);

            // With redirects disabled, a 3xx is not an image — reject it
            // explicitly instead of importing whatever small body it sent.
            if ($response->getStatusCode() >= 300) {
                Craft::warning("Image download got HTTP {$response->getStatusCode()} (redirects are disabled): $url", __METHOD__);
                $this->_lastError = 'It couldn’t be downloaded.';

                return null;
            }

            if (!is_file($tempPath) || filesize($tempPath) === 0) {
                Craft::warning("Downloaded file is empty or missing: $url", __METHOD__);
                $this->_lastError = 'The downloaded file was empty.';

                return null;
            }

            // Belt and braces — the on_headers/progress callbacks above
            // should already have aborted an oversize transfer, but check
            // the file that actually landed too.
            if (filesize($tempPath) > $maxBytes) {
                Craft::warning($oversizeMessage, __METHOD__);
                $this->_lastError = $limitMessage;

                return null;
            }

            // Before saveElement, which may rewrite the file.
            $sha256 = hash_file('sha256', $tempPath) ?: null;

            $asset = new Asset();
            $asset->setScenario(Asset::SCENARIO_CREATE);
            // Auto-suffix on an on-disk filename collision (see this
            // method's docblock) instead of erroring — a distinct,
            // differently-keyed asset sharing a filename with one already in
            // this folder is expected, not a validation failure.
            $asset->avoidFilenameConflicts = true;
            $asset->tempFilePath = $tempPath;
            // newLocation is what SCENARIO_CREATE validation requires — format: {folder:X}filename
            $asset->newLocation  = "{folder:{$folder->id}}{$filename}";
            $asset->title        = pathinfo($filename, PATHINFO_FILENAME);

            if ($alt !== null) {
                $asset->alt = $alt;
            }

            if ($mapKey !== null && $mapKey !== '') {
                $transaction = Craft::$app->getDb()->beginTransaction();
            }

            $saved = Craft::$app->getElements()->saveElement($asset);

            if (!$saved) {
                $errors = implode(', ', $asset->getFirstErrors());
                Craft::warning("Failed to save asset '{$filename}': {$errors}", __METHOD__);
                $this->_lastError = $errors !== '' ? $errors : 'Craft couldn’t save it.';
                $transaction?->rollBack();

                return null;
            }

            if ($transaction !== null) {
                $this->_upsertAssetMap($mapKey, $asset->id, $sha256);
                $transaction->commit();
            }

            return ['id' => $asset->id, 'filename' => $filename, 'reused' => false, 'sha256' => $sha256];
        } catch (Throwable $e) {
            if ($transaction !== null && $transaction->getIsActive()) {
                $transaction->rollBack();
            }

            // An on_headers abort arrives wrapped in a Guzzle
            // RequestException; a progress abort (curl calls that callback
            // directly, no Guzzle wrapping) doesn't need unwrapping —
            // check both so either one logs the identical oversize-limit
            // text the post-hoc check above uses, not a generic
            // "Exception importing image" one.
            $cause = $e instanceof RequestException && $e->getPrevious() !== null
                ? $e->getPrevious()
                : $e;

            if ($cause instanceof \RuntimeException && $cause->getMessage() === $oversizeMessage) {
                Craft::warning($oversizeMessage, __METHOD__);
                $this->_lastError = $limitMessage;
            } else {
                Craft::warning("Exception importing image '{$filename}': " . $e->getMessage(), __METHOD__);
                // The asset is only made once the download is in.
                $this->_lastError = isset($asset) ? 'Craft couldn’t save it.' : 'It couldn’t be downloaded.';
            }

            return null;
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * Extracts just the base filename from a ContentIQ S3 key.
     *
     * The key format is 'project/path/to/filename.jpg'. Returns the last segment.
     *
     * @param string $key
     * @return string
     */
    private function _filenameFromKey(string $key): string
    {
        if ($key === '') {
            return '';
        }

        // Strip any thumbnail path segment (e.g. '.thumbs/') used by ContentIQ.
        $basename = basename($key);

        return $basename !== '.' ? $basename : '';
    }

    /**
     * Extracts a filename from a URL as a fallback.
     *
     * Strips query strings before extracting the basename.
     *
     * @param string $url
     * @return string
     */
    private function _filenameFromUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        if ($path === null || $path === false) {
            return '';
        }

        return basename($path);
    }
}
