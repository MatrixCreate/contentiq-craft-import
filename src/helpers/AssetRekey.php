<?php

namespace matrixcreate\contentiqimporter\helpers;

use DateTimeImmutable;
use DateTimeInterface;
use Throwable;

/**
 * Pure decisions for the re-key: which of ContentiQ's "moved" pairs may change
 * the key a file is stored under (`contentiq_asset_syncs.image_key`), so a file
 * moved or renamed in ContentiQ is not downloaded a second time.
 *
 * The one thing that must never happen is the wrong picture on a site. A second
 * copy is acceptable, so every doubt skips the pair.
 *
 * Craft-free — unit tested without booting Craft.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.48.0
 */
class AssetRekey
{
    // Constants
    // =========================================================================

    /** @var int Length of `contentiq_asset_syncs.image_key`. */
    private const MAX_KEY_LENGTH = 255;

    // Public Methods
    // =========================================================================

    /**
     * The `moved` list of a `GET assets/moved` answer, or null when the answer
     * isn't shaped like one.
     *
     * @param mixed $data Decoded response body.
     * @return array|null
     */
    public static function pairs(mixed $data): ?array
    {
        return is_array($data) && is_array($data['moved'] ?? null) ? $data['moved'] : null;
    }

    /**
     * Whether a copy brought in at `$copyDate` can be of the file the pair is
     * about. No date on either side, or a copy older than `not_before`, is no.
     * Strict: no tolerance for clocks.
     *
     * @param mixed                  $notBefore The pair's `not_before` (ISO 8601 with a zone).
     * @param DateTimeInterface|null $copyDate  The asset element's `dateCreated`.
     * @return bool
     */
    public static function isNewEnough(mixed $notBefore, ?DateTimeInterface $copyDate): bool
    {
        $limit = self::moment($notBefore);

        return $copyDate !== null && $limit !== null && $copyDate >= $limit;
    }

    /**
     * A date as ContentiQ sends it (ISO 8601 with a zone), or null when it
     * can't be read.
     *
     * @param mixed $value
     * @return DateTimeImmutable|null
     */
    public static function moment(mixed $value): ?DateTimeImmutable
    {
        // A time with no zone would be read in the server's own — refuse it.
        if (!is_string($value)
            || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d(\.\d+)?)?(Z|[+-]\d\d:?\d\d)$/', $value)
        ) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Applies the pairs one at a time: each one sees what the ones before it wrote.
     *
     * @param array    $pairs    `[{from, to, not_before}]`
     * @param callable $findRow  `fn(string $key): ?array{id: int, element_id: int, image_key: string, rekeyed_key?: ?string, rekeyed_element_id?: ?int}`
     * @param callable $isOwner  `fn(array $row): bool` — false when another key owns the row's element.
     * @param callable $copyDate `fn(int $elementId): ?DateTimeInterface` — null for a missing or trashed asset.
     * @param callable $rename   `fn(int $rowId, string $to, int $elementId): void` — stores the key, and the note
     * @param bool     $dryRun   Decide, write nothing.
     * @return array{rekeyed: int, failed: int}
     */
    public static function apply(
        array $pairs,
        callable $findRow,
        callable $isOwner,
        callable $copyDate,
        callable $rename,
        bool $dryRun = false,
    ): array {
        $counts  = ['rekeyed' => 0, 'failed' => 0];
        $targets = [];

        foreach ($pairs as $pair) {
            if (is_array($pair) && is_string($pair['to'] ?? null)) {
                $targets[$pair['to']] = true;
            }
        }

        foreach ($pairs as $pair) {
            $from = is_array($pair) ? ($pair['from'] ?? null) : null;
            $to   = is_array($pair) ? ($pair['to'] ?? null) : null;

            if (!is_string($from) || !is_string($to) || $from === '' || $to === '' || $from === $to
                || strlen($to) > self::MAX_KEY_LENGTH
                // A chain: a key some pair arrives at is never moved on.
                || isset($targets[$from])
            ) {
                continue;
            }

            try {
                $row = $findRow($from);

                // Exact match only: a case-insensitive database would hand
                // back another file's row for a key differing in case.
                if ($row === null || (string)$row['image_key'] !== $from) {
                    continue;
                }

                // `to` already stored: the second copy exists (and the column is unique).
                if ($findRow($to) !== null) {
                    continue;
                }

                $date = $copyDate((int)$row['element_id']);

                if (!$isOwner($row) || $date === null
                    || (!self::isNoted($row) && !self::isNewEnough($pair['not_before'] ?? null, $date))
                ) {
                    continue;
                }

                if (!$dryRun) {
                    $rename((int)$row['id'], $to, (int)$row['element_id']);
                }

                $counts['rekeyed']++;
            } catch (Throwable) {
                $counts['failed']++;
            }
        }

        return $counts;
    }

    /**
     * Whether this importer itself re-keyed this very copy to the key it is
     * stored under now. Such a copy is that file's, however old it is, so it
     * needs no date. The note counts only while both halves still match the
     * row; no note (or no columns yet) leaves the date rule.
     *
     * @param array $row
     * @return bool
     */
    public static function isNoted(array $row): bool
    {
        return ($row['rekeyed_key'] ?? null) === (string)$row['image_key']
            && (int)($row['rekeyed_element_id'] ?? 0) === (int)$row['element_id'];
    }
}
