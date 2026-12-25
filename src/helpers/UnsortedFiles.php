<?php

namespace matrixcreate\contentiqimporter\helpers;

use Throwable;

/**
 * Pure decisions for "Also import Unsorted files": where a file goes, how a
 * page of ContentiQ's list is read, how far the import has got, and what the
 * report says.
 *
 * Progress lives in `run.state['unsorted']` and is saved after every file, so a
 * stopped run carries on after the last one it finished.
 *
 * Craft-free — unit tested without booting Craft.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.48.0
 */
class UnsortedFiles
{
    // Constants
    // =========================================================================

    /** @var string Folder for a file ContentiQ names no (usable) folder for. */
    public const DEFAULT_FOLDER = 'Unsorted';

    /** @var string The warning when the pass stopped before the end of the list. */
    public const STOPPED_WARNING = 'Something went wrong importing the Unsorted files. Sync again with “Also import Unsorted files” ticked to get the rest.';

    /**
     * @var int Failures kept by name. `run.state` is a TEXT column, so the rest
     *   are only counted (each one is in the Craft log).
     */
    public const MAX_NAMED_FAILURES = 50;

    /** @var int Times a file may take the worker down before it is passed over. */
    private const MAX_CRASHES = 2;

    // Public Methods
    // =========================================================================

    /**
     * Whether a storage key belongs to no page: its second segment starts with
     * `_` (`12/_library/team.jpg`). The page pass never moves such a file, so
     * it cannot be moved back and forth with the Unsorted pass.
     *
     * @param string $key
     * @return bool
     */
    public static function isPageLessKey(string $key): bool
    {
        return str_starts_with(explode('/', $key)[1] ?? '', '_');
    }

    /**
     * The folder a listed file goes in: its `folder` inside the base
     * `assetFolder`, under both folder strategies. Never the base folder
     * itself. See docs/assets.md for how it sits beside page folders.
     *
     * @param string        $base      The configured `assetFolder` (may be `''`).
     * @param mixed         $folder    The item's `folder`.
     * @param callable|null $sanitizer See AssetFolderPath::forDocument().
     * @return string
     */
    public static function folderPath(string $base, mixed $folder, ?callable $sanitizer = null): string
    {
        // A name of only dots would climb out of the base folder.
        if (is_string($folder) && trim($folder, ". \t") !== '') {
            $path = AssetFolderPath::withSubfolder($base, $folder, $sanitizer);

            if ($path !== $base) {
                return $path;
            }
        }

        return AssetFolderPath::withSubfolder($base, self::DEFAULT_FOLDER, $sanitizer);
    }

    /**
     * Progress at the start of a run.
     *
     * @return array
     */
    public static function start(): array
    {
        return [
            'after'      => 0,
            'current'    => null,
            'crashes'    => 0,
            'rateLimits' => 0,
            'imported'   => 0,
            'here'       => 0,
            'failed'     => 0,
            'failures'   => [],
            'notes'      => [],
            'warning'    => null,
            'done'       => false,
        ];
    }

    /**
     * Reads one page of `GET assets/unfiled`, or null when it can't be used
     * (not shaped like one, or an item with no `id` to record progress by).
     *
     * @param mixed $data  Decoded response body.
     * @param int   $after The id asked for; items up to it are already done.
     * @return array{items: array, next: int|null}|null
     */
    public static function readPage(mixed $data, int $after): ?array
    {
        if (!is_array($data) || !is_array($data['assets'] ?? null)) {
            return null;
        }

        $next = $data['next'] ?? null;

        if ($next !== null && !is_int($next)) {
            return null;
        }

        $items = [];

        foreach ($data['assets'] as $item) {
            if (!is_array($item) || !is_int($item['id'] ?? null)) {
                return null;
            }

            if ($item['id'] > $after) {
                $items[] = $item;
            }
        }

        usort($items, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return ['items' => $items, 'next' => $next];
    }

    /**
     * Imports the items of one page, saving progress before and after each.
     *
     * @param array    $progress  See self::start().
     * @param array    $items     From self::readPage().
     * @param callable $import    `fn(array $item): array{outcome: 'imported'|'here'|'failed', reason?: ?string, warning?: ?string}`
     * @param callable $save      `fn(array $progress): void`
     * @param callable $outOfTime `fn(): bool` — asked after each file.
     * @return array{progress: array, complete: bool} `complete` is false when time ran out first.
     */
    public static function runItems(array $progress, array $items, callable $import, callable $save, callable $outOfTime): array
    {
        $count = count($items);

        foreach (array_values($items) as $index => $item) {
            $id = (int)$item['id'];

            // Still marked as in progress: the last execution died on it.
            $progress['crashes'] = $progress['current'] === $id ? $progress['crashes'] + 1 : 0;
            $progress['current'] = $id;
            $save($progress);

            if ($progress['crashes'] >= self::MAX_CRASHES) {
                $progress = self::fail($progress, self::name($item), 'The import stopped on this file twice.');
            } else {
                try {
                    $outcome = $import($item);
                } catch (Throwable $e) {
                    $outcome = ['outcome' => 'failed', 'reason' => $e->getMessage()];
                }

                if ($outcome['outcome'] === 'failed') {
                    $progress = self::fail($progress, self::name($item), (string)($outcome['reason'] ?? '') ?: 'It couldn’t be imported.');
                } else {
                    $progress[$outcome['outcome'] === 'imported' ? 'imported' : 'here']++;
                }

                if (!empty($outcome['warning']) && count($progress['notes']) < self::MAX_NAMED_FAILURES) {
                    $progress['notes'][] = mb_substr((string)$outcome['warning'], 0, 200);
                }
            }

            $progress['after']   = $id;
            $progress['current'] = null;
            $save($progress);

            if ($index < $count - 1 && $outOfTime()) {
                return ['progress' => $progress, 'complete' => false];
            }
        }

        return ['progress' => $progress, 'complete' => true];
    }

    /**
     * The report's counts line. Parts that are nought are left out.
     *
     * @param int $imported
     * @param int $here
     * @param int $failed
     * @return string
     */
    public static function reportLine(int $imported, int $here, int $failed): string
    {
        $parts = [];

        if ($imported > 0) {
            $parts[] = "{$imported} imported";
        }

        if ($here > 0) {
            $parts[] = "{$here} already here";
        }

        if ($failed > 0) {
            $parts[] = "{$failed} failed";
        }

        return 'Unsorted files: ' . ($parts !== [] ? implode(', ', $parts) : 'none to import');
    }

    /**
     * What the sync report shows, or null when this run has nothing to say
     * about Unsorted files (not asked for, or not finished).
     *
     * @param array|null $progress `run.state['unsorted']`.
     * @return array{line: string|null, failures: string[], notes: string[], warning: string|null}|null
     */
    public static function report(?array $progress): ?array
    {
        if ($progress === null || empty($progress['done'])) {
            return null;
        }

        $progress += self::start();
        $warning   = $progress['warning'];
        $any       = $progress['imported'] + $progress['here'] + $progress['failed'] > 0;
        $failures  = $progress['failures'];
        $unnamed   = $progress['failed'] - count($failures);

        if ($unnamed > 0) {
            $failures[] = "{$unnamed} more failed. The Craft log names them.";
        }

        return [
            // "none to import" would be untrue when the list never arrived.
            'line'     => $any || $warning === null
                ? self::reportLine($progress['imported'], $progress['here'], $progress['failed'])
                : null,
            'failures' => $failures,
            'notes'    => $progress['notes'],
            'warning'  => $warning,
        ];
    }

    /**
     * The name a person knows a listed file by.
     *
     * @param array $item
     * @return string
     */
    public static function name(array $item): string
    {
        // Never throws, whatever the list sent: it is called outside the
        // per-file try, where a throw would lose every file after this one.
        $name = is_string($item['filename'] ?? null) ? $item['filename'] : '';

        if ($name === '' && is_string($item['key'] ?? null)) {
            $name = basename($item['key']);
        }

        if ($name === '') {
            $name = 'file ' . (is_int($item['id'] ?? null) ? $item['id'] : '');
        }

        return mb_substr($name, 0, 100);
    }

    // Private Methods
    // =========================================================================

    /**
     * Counts a failure, and keeps its name and reason while there is room.
     *
     * @param array  $progress
     * @param string $name
     * @param string $reason
     * @return array
     */
    private static function fail(array $progress, string $name, string $reason): array
    {
        $progress['failed']++;

        if (count($progress['failures']) < self::MAX_NAMED_FAILURES) {
            $progress['failures'][] = "{$name}: " . mb_substr($reason, 0, 200);
        }

        return $progress;
    }
}
