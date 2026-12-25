<?php

namespace matrixcreate\contentiqimporter\helpers;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

/**
 * Pure decisions for replaced files: which stored copies are no longer what
 * ContentiQ has at their key, from `GET assets/fingerprints`. Such a copy is
 * set aside — its row's key changes, nothing else does — so the passes that
 * follow download the new file as a new asset. The old asset stays, with every
 * page that uses it.
 *
 * Craft-free — unit tested without booting Craft.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.48.0
 */
class AssetFingerprint
{
    // Constants
    // =========================================================================

    /** @var int Length of `contentiq_asset_syncs.image_key`, in characters. */
    private const MAX_KEY_LENGTH = 255;

    // Public Methods
    // =========================================================================

    /**
     * A `GET assets/fingerprints` answer, or null when it isn't shaped like one.
     *
     * @param mixed $data Decoded response body.
     * @return array{complete: bool, fingerprints: array}|null
     */
    public static function feed(mixed $data): ?array
    {
        if (!is_array($data) || !is_bool($data['complete'] ?? null) || !is_array($data['fingerprints'] ?? null)) {
            return null;
        }

        return ['complete' => $data['complete'], 'fingerprints' => $data['fingerprints']];
    }

    /**
     * Whether an entry of the list can be read: a real sha256 and both dates.
     *
     * @param mixed $fingerprint
     * @return bool
     */
    public static function isReadable(mixed $fingerprint): bool
    {
        return is_array($fingerprint)
            && self::_hasHash($fingerprint)
            && AssetRekey::moment($fingerprint['bytes_since'] ?? null) !== null
            && AssetRekey::moment($fingerprint['key_since'] ?? null) !== null;
    }

    /**
     * Whether an asset nothing claims, found by its file name, may be taken for
     * the file now at a key: only one made since those bytes and since the file
     * took the key. No re-key note: it is about a row, and this asset has none.
     *
     * @param DateTimeInterface|null $elementDate The asset's `dateCreated`.
     * @param array                  $fingerprint A readable entry.
     * @return bool
     */
    public static function mayAdopt(?DateTimeInterface $elementDate, array $fingerprint): bool
    {
        return AssetRekey::isNewEnough($fingerprint['bytes_since'] ?? null, $elementDate)
            && AssetRekey::isNewEnough($fingerprint['key_since'] ?? null, $elementDate);
    }

    /**
     * Whether a row is the set-aside copy of a key. Rebuilt, not cut back: a
     * long key is shortened when set aside.
     *
     * @param array  $row `{id, image_key}`
     * @param string $key
     * @return bool
     */
    public static function isAsideCopy(array $row, string $key): bool
    {
        return self::asideKey($key, (int)$row['id']) === (string)$row['image_key'];
    }

    /**
     * Of the rows whose assets sit in one gallery folder, the elements that are
     * old copies of a file whose current copy is in the folder too, or is one of
     * `$elsewhere`. An element that also holds a current row is never one of
     * them.
     *
     * @param array    $rows      `{id, element_id, image_key}`, every one of the folder's.
     * @param string[] $elsewhere Keys this page's file list puts in another place,
     *                            whose current copy exists.
     * @return int[] Element ids.
     */
    public static function replacedElementIds(array $rows, array $elsewhere = []): array
    {
        $aside   = [];
        $current = [];

        foreach ($rows as $row) {
            // A set-aside key is never a current one: a long key is shortened,
            // and another copy of it would rebuild to match.
            if (preg_match('/#replaced-\d+$/', (string)$row['image_key'])) {
                $aside[] = $row;
            } else {
                $current[(int)$row['element_id']][] = (string)$row['image_key'];
            }
        }

        $keys = array_merge($elsewhere, ...array_values($current));
        $ids  = [];

        foreach ($aside as $row) {
            $elementId = (int)$row['element_id'];

            if (isset($current[$elementId])) {
                continue;
            }

            foreach ($keys as $key) {
                if (self::isAsideCopy($row, $key)) {
                    $ids[$elementId] = $elementId;
                    break;
                }
            }
        }

        return array_values($ids);
    }

    /**
     * Whether a stored copy is of other bytes than ContentiQ now has at its key.
     *
     * With a record (the sha256 of what was downloaded) only the two hashes are
     * compared: Craft re-encodes pictures and editors crop them, so the asset
     * itself says nothing. Without one, the copy is kept only if it was made
     * since those bytes, and since the file took this key (or the re-key put
     * it there).
     *
     * @param array $row         The sync row, with `elementDateCreated` (UTC, as Craft stores it).
     * @param array $fingerprint `{sha256, bytes_since, key_since}`
     * @return bool
     */
    public static function isReplaced(array $row, array $fingerprint): bool
    {
        $record = (string)($row['source_sha256'] ?? '');

        if ($record !== '') {
            return strcasecmp($record, $fingerprint['sha256']) !== 0;
        }

        $created = self::_utc($row['elementDateCreated'] ?? null);

        return !AssetRekey::isNewEnough($fingerprint['bytes_since'] ?? null, $created)
            || (!AssetRekey::isNoted($row) && !AssetRekey::isNewEnough($fingerprint['key_since'] ?? null, $created));
    }

    /**
     * The key a set-aside row is stored under. No ContentiQ key answers to it,
     * the row id keeps it unique, and the key part is cut to fit the column.
     *
     * @param string $key
     * @param int    $rowId
     * @return string
     */
    public static function asideKey(string $key, int $rowId): string
    {
        $suffix = "#replaced-{$rowId}";

        return mb_substr($key, 0, self::MAX_KEY_LENGTH - strlen($suffix), 'UTF-8') . $suffix;
    }

    /**
     * Sets aside every row whose copy was replaced. A key ContentiQ didn't send
     * is left alone.
     *
     * @param array    $rows         Sync rows: `{id, element_id, image_key, source_sha256?, rekeyed_key?, rekeyed_element_id?, elementDateCreated}`
     * @param array    $fingerprints `[key => {sha256, bytes_since, key_since}]`
     * @param callable $rename       `fn(int $rowId, string $to): void`
     * @return array{setAside: int, failed: int}
     */
    public static function apply(array $rows, array $fingerprints, callable $rename): array
    {
        $counts = ['setAside' => 0, 'failed' => 0];

        foreach ($rows as $row) {
            $key = (string)$row['image_key'];

            // Exact key, case included: this is a PHP array lookup.
            if (!array_key_exists($key, $fingerprints)) {
                continue;
            }

            try {
                $fingerprint = $fingerprints[$key];

                // Never set a copy aside on a format slip: an entry, or with
                // no record a date, that can't be read keeps it.
                if (!is_array($fingerprint) || !self::_hasHash($fingerprint)
                    || ((string)($row['source_sha256'] ?? '') === ''
                        && (!self::isReadable($fingerprint) || self::_utc($row['elementDateCreated'] ?? null) === null))
                ) {
                    $counts['failed']++;
                    continue;
                }

                if (self::isReplaced($row, $fingerprint)) {
                    $rename((int)$row['id'], self::asideKey($key, (int)$row['id']));
                    $counts['setAside']++;
                }
            } catch (Throwable) {
                $counts['failed']++;
            }
        }

        return $counts;
    }

    // Private Methods
    // =========================================================================

    private static function _hasHash(array $fingerprint): bool
    {
        return is_string($fingerprint['sha256'] ?? null)
            && preg_match('/^[0-9a-f]{64}$/i', $fingerprint['sha256']) === 1;
    }

    /**
     * A date column's value. Craft stores UTC and writes no zone, so it must
     * not be read in the server's own.
     *
     * @param mixed $value
     * @return DateTimeInterface|null
     */
    private static function _utc(mixed $value): ?DateTimeInterface
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }
}
