<?php

namespace matrixcreate\contentiqimporter\services;

use Craft;
use craft\db\Query;
use craft\elements\Asset;
use craft\helpers\Db;
use matrixcreate\contentiqimporter\ContentIQImporter;
use matrixcreate\contentiqimporter\helpers\AssetFingerprint;
use matrixcreate\contentiqimporter\helpers\AssetRekey;
use Throwable;
use yii\base\Component;

/**
 * Re-key: run at the start of every sync, before globals and pages. A file
 * moved or renamed in ContentiQ has a new key; changing the stored key (and
 * nothing else) lets the rest of the sync find the copy it already has.
 *
 * Replaced files come next (setAsideReplaced()): a copy that is no longer
 * what ContentiQ has at its key stops answering to it, so the rest of the
 * sync downloads the new file.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.48.0
 */
class AssetRekeyService extends Component
{
    // Constants
    // =========================================================================

    /** @var string The one warning a failed re-key puts on the run's report. */
    public const WARNING = 'Couldn’t check ContentiQ for moved or renamed files. Any that moved may have been imported again as a second copy.';

    /** @var string The one warning the check for replaced files puts on the run's report. */
    public const REPLACED_WARNING = 'Couldn’t check ContentiQ for all replaced files, so some may still be the old version. Sync again in a few minutes.';

    /** @var int Longest wait (seconds) before the one retry. */
    private const MAX_WAIT = 10;

    /** @var int Wait when ContentiQ names none. */
    private const DEFAULT_WAIT = 2;

    // Public Properties
    // =========================================================================

    /**
     * @var \Closure|null `fn(int $seconds): void` — replaces sleep() in tests.
     */
    public ?\Closure $wait = null;

    // Private Properties
    // =========================================================================

    /**
     * @var array|null The fingerprints last read in this process (`[key => entry]`,
     *                 empty when the read failed), null when none are loaded.
     */
    private ?array $_fingerprints = null;

    // Public Methods
    // =========================================================================

    /**
     * Never throws. An older ContentiQ (404) and an unconfigured API are silent.
     *
     * @param bool $dryRun      A dry run writes nothing, so nothing is asked either.
     * @param bool $interactive A person's web request (the sidebar sync): one
     *                          request with a shorter timeout, no wait, no retry.
     * @return string|null The warning for the run's report, or null.
     */
    public function run(bool $dryRun = false, bool $interactive = false): ?string
    {
        if ($dryRun) {
            return null;
        }

        try {
            $response = $interactive
                ? ContentIQImporter::$plugin->api->fetchMovedAssets(5, 3)
                : $this->_fetch(static fn () => ContentIQImporter::$plugin->api->fetchMovedAssets());

            if (!$response['configured'] || $response['status'] === 404) {
                return null;
            }

            $pairs = $response['success'] ? AssetRekey::pairs($response['data']) : null;

            if ($pairs === null) {
                Craft::warning('ContentIQImporter: re-key skipped — ' . ($response['error'] ?? 'unexpected response'), __METHOD__);

                return self::WARNING;
            }

            $counts = AssetRekey::apply(
                $pairs,
                // Every column: the note's may not exist yet (code loaded
                // before `craft up`), so they can't be named.
                static fn (string $key): ?array => (new Query())
                    ->from('{{%contentiq_asset_syncs}}')
                    ->where(['image_key' => $key])
                    ->one() ?: null,
                // Same rule as ImageImportService's self-heal: of several
                // keys on one element, only the oldest row's is trusted.
                static fn (array $row): bool => !(new Query())
                    ->from('{{%contentiq_asset_syncs}}')
                    ->where(['element_id' => $row['element_id']])
                    ->andWhere(['<', 'id', $row['id']])
                    ->exists(),
                // The ELEMENT's dateCreated: the sync row can be written much
                // later, when an existing file is adopted by its name.
                static fn (int $elementId): ?\DateTimeInterface => Asset::find()->id($elementId)->status(null)->one()?->dateCreated,
                static function (int $rowId, string $to, int $elementId): void {
                    $update = static fn (array $values) => Craft::$app->getDb()->createCommand()->update(
                        '{{%contentiq_asset_syncs}}',
                        $values,
                        ['id' => $rowId],
                    )->execute();
                    $values = ['image_key' => $to, 'dateUpdated' => Db::prepareDateForDb(new \DateTime())];

                    try {
                        $update($values + ['rekeyed_key' => $to, 'rekeyed_element_id' => $elementId]);
                    } catch (Throwable) {
                        // The note can't be written: the key still is.
                        $update($values);
                    }
                },
            );

            if ($counts['rekeyed'] > 0) {
                Craft::info("ContentIQImporter: re-keyed {$counts['rekeyed']} moved file(s).", __METHOD__);
            }

            return $counts['failed'] > 0 ? self::WARNING : null;
        } catch (Throwable $e) {
            Craft::warning('ContentIQImporter: re-key failed — ' . $e->getMessage(), __METHOD__);

            return self::WARNING;
        }
    }

    /**
     * Run straight after run(), so a moved file is judged under its new key,
     * and before globals and pages. Never throws; an older ContentiQ (404) and
     * an unconfigured API are silent. Nothing is deleted.
     *
     * @param bool $dryRun      As for run().
     * @param bool $interactive As for run().
     * @return string|null The warning for the run's report, or null.
     */
    public function setAsideReplaced(bool $dryRun = false, bool $interactive = false): ?string
    {
        $this->forgetFingerprints();

        if ($dryRun) {
            return null;
        }

        try {
            $response = $interactive
                ? ContentIQImporter::$plugin->api->fetchAssetFingerprints(5, 3)
                : $this->_fetch(static fn () => ContentIQImporter::$plugin->api->fetchAssetFingerprints());

            // Read once: whatever this answer is, it isn't asked for again.
            $this->_fingerprints = [];

            if (!$response['configured'] || $response['status'] === 404) {
                return null;
            }

            $feed = $response['success'] ? AssetFingerprint::feed($response['data']) : null;

            if ($feed === null) {
                Craft::warning('ContentIQImporter: replaced-file check skipped — ' . ($response['error'] ?? 'unexpected response'), __METHOD__);

                return self::REPLACED_WARNING;
            }

            $this->_fingerprints = $feed['fingerprints'];

            // Every column (the new ones may not exist before `craft up`),
            // with the ELEMENT's date: the row's own can be much later.
            $rows = (new Query())
                ->select(['s.*', 'elementDateCreated' => 'e.dateCreated'])
                ->from(['s' => '{{%contentiq_asset_syncs}}'])
                ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[s.element_id]]')
                ->all();

            $hasNote = Craft::$app->getDb()->columnExists('{{%contentiq_asset_syncs}}', 'rekeyed_key');

            $counts = AssetFingerprint::apply(
                $rows,
                $feed['fingerprints'],
                static function (int $rowId, string $to) use ($hasNote): void {
                    $values = ['image_key' => $to, 'dateUpdated' => Db::prepareDateForDb(new \DateTime())];

                    // The re-key's note goes in the same write.
                    if ($hasNote) {
                        $values += ['rekeyed_key' => null, 'rekeyed_element_id' => null];
                    }

                    Craft::$app->getDb()->createCommand()
                        ->update('{{%contentiq_asset_syncs}}', $values, ['id' => $rowId])
                        ->execute();
                },
            );

            if ($counts['setAside'] > 0) {
                Craft::info("ContentIQImporter: set aside {$counts['setAside']} replaced file(s).", __METHOD__);
            }

            return $counts['failed'] > 0 || !$feed['complete'] ? self::REPLACED_WARNING : null;
        } catch (Throwable $e) {
            Craft::warning('ContentIQImporter: replaced-file check failed — ' . $e->getMessage(), __METHOD__);

            return self::REPLACED_WARNING;
        }
    }

    /**
     * What ContentiQ has at a key, for the filename adoption. A page job may
     * run in another process from the pass, so with nothing loaded it is asked
     * for once: one short request, no retry. Never throws.
     *
     * @param string $key
     * @return array|null `{sha256, bytes_since, key_since}`, null when there is
     *                    no readable entry for exactly this key.
     */
    public function fingerprintFor(string $key): ?array
    {
        if ($this->_fingerprints === null) {
            $this->_fingerprints = [];

            try {
                $response = ContentIQImporter::$plugin->api->fetchAssetFingerprints(5, 3);
                $feed     = $response['success'] ? AssetFingerprint::feed($response['data']) : null;

                $this->_fingerprints = $feed['fingerprints'] ?? [];
            } catch (Throwable $e) {
                Craft::warning('ContentIQImporter: could not read the fingerprints — ' . $e->getMessage(), __METHOD__);
            }
        }

        $fingerprint = $this->_fingerprints[$key] ?? null;

        return AssetFingerprint::isReadable($fingerprint) ? $fingerprint : null;
    }

    /**
     * Drops the loaded fingerprints, so a long-lived worker never uses an old list.
     */
    public function forgetFingerprints(): void
    {
        $this->_fingerprints = null;
    }

    // Private Methods
    // =========================================================================

    /**
     * The request, asked once more after a short wait when the failure may
     * pass: a 429, a 5xx, or no answer at all (timeout, connection). Worth it
     * because a missed re-key leaves second copies that stay, and a missed
     * replacement leaves the old picture on the pages synced.
     *
     * @param \Closure $request One of the API service's asset feeds.
     * @return array See ContentIQApiService::fetchMovedAssets().
     */
    private function _fetch(\Closure $request): array
    {
        $response = $request();
        $status   = $response['status'];

        if ($response['success'] || !$response['configured'] || ($status !== 0 && $status !== 429 && $status < 500)) {
            return $response;
        }

        $seconds = min(self::MAX_WAIT, $response['retryAfter'] ?? self::DEFAULT_WAIT);

        $this->wait !== null ? ($this->wait)($seconds) : sleep($seconds);

        return $request();
    }
}
