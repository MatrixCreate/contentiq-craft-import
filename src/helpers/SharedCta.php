<?php

namespace matrixcreate\contentiqimporter\helpers;

/**
 * Pure helpers for shared Call to Action entries (export schema 1.9.0).
 *
 * A "shared" Call to Action is ONE `callsToAction` entry, written by its own
 * ContentIQ page (`document.content_type: "calls_to_action"`) and related by
 * every page block that links to it (`fields.shared_id`). The wire contract
 * is frozen in tests/fixtures/shared-cta-contract.json; these helpers read
 * it without touching Craft so the decisions are unit-testable.
 *
 * Pure and Craft-free — safe to unit test without booting Craft.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.45.0
 */
class SharedCta
{
    // Constants
    // =========================================================================

    /** `document.content_type` of a Call to Action page entry. */
    public const CONTENT_TYPE = 'calls_to_action';

    /** Craft section handle shared entries live in. */
    public const SECTION_HANDLE = 'callsToAction';

    /** Craft entry type handle shared entries use. */
    public const ENTRY_TYPE_HANDLE = 'callToActionEntry';

    // Public Methods
    // =========================================================================

    /**
     * The shared id a call_to_action block links to, or null for an ordinary
     * (unlinked) block. Whitespace-only counts as absent.
     *
     * @param array $ctaBlock A raw call_to_action block.
     * @return string|null
     */
    public static function sharedId(array $ctaBlock): ?string
    {
        $id = $ctaBlock['fields']['shared_id'] ?? null;

        if (!is_string($id) || trim($id) === '') {
            return null;
        }

        return trim($id);
    }

    /**
     * Whether a block carries the Call to Action's content (carried host or
     * the CTA page's own block) rather than being link-only. A link-only host
     * has `nodes: []`, `buttons: []` and both images null — it looks like an
     * empty CTA but must never create, overwrite or blank anything.
     *
     * @param array $ctaBlock A raw call_to_action block.
     * @return bool
     */
    public static function carriesContent(array $ctaBlock): bool
    {
        $fields = $ctaBlock['fields'] ?? [];

        return !empty($fields['nodes'])
            || !empty($fields['buttons'])
            || !empty($fields['image'])
            || !empty($fields['background_image']);
    }

    /**
     * The block's variable text and where it comes from, as the plain-text
     * field values to store. Both are always returned (empty string when
     * absent) so a re-sync clears a stale value.
     *
     * `variable_value` wins; `variable_source` is only `page_title` (the
     * templates then use the rendering page's own title); anything else is
     * empty.
     *
     * @param array $ctaBlock A raw call_to_action block.
     * @return array{value: string, source: string}
     */
    public static function variable(array $ctaBlock): array
    {
        $fields = $ctaBlock['fields'] ?? [];
        $value  = $fields['variable_value'] ?? null;
        $source = $fields['variable_source'] ?? null;

        return [
            'value'  => is_string($value) ? $value : '',
            'source' => $source === 'page_title' ? 'page_title' : '',
        ];
    }

    /**
     * The shared id of a Call to Action PAGE entry: the block's own
     * `shared_id`, else `cta-page-{document.id}`. Null when neither exists.
     *
     * @param array $pageData A decoded single-page export.
     * @return string|null
     */
    public static function sharedIdForPage(array $pageData): ?string
    {
        foreach ($pageData['blocks'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'call_to_action') {
                $id = self::sharedId($block);

                if ($id !== null) {
                    return $id;
                }
            }
        }

        $docId = $pageData['document']['id'] ?? null;

        return is_numeric($docId) ? 'cta-page-' . (int)$docId : null;
    }

    /**
     * The numeric ContentIQ page id inside a `cta-page-{id}` shared id, or
     * null for any other shape.
     *
     * @param string $sharedId
     * @return int|null
     */
    public static function pageIdFromSharedId(string $sharedId): ?int
    {
        return preg_match('/^cta-page-(\d+)$/', $sharedId, $m) === 1 ? (int)$m[1] : null;
    }

    /**
     * What a host block should do given whether the shared entry exists in
     * the CMS. Every host is create-if-missing only — never an update.
     *
     *   'relate'  — the entry exists; relate it (carried content ignored).
     *   'create'  — missing, and the block carries content: create it once.
     *   'omit'    — missing and link-only (G7): warn and drop the block.
     *
     * @param array $ctaBlock A raw call_to_action block with a shared_id.
     * @param bool  $entryExists Whether a live shared entry already exists.
     * @return 'relate'|'create'|'omit'
     */
    public static function hostAction(array $ctaBlock, bool $entryExists): string
    {
        if ($entryExists) {
            return 'relate';
        }

        return self::carriesContent($ctaBlock) ? 'create' : 'omit';
    }

    /**
     * Sorts planned export entries so Call to Action pages come first
     * (stable otherwise). Hosts then always find their shared entry already
     * written; the host copy stays only the create-if-missing fallback.
     *
     * @param array<int, array> $entries Each with a 'content_type' key.
     * @return array<int, array> Re-indexed.
     */
    public static function ctaFirst(array $entries): array
    {
        $cta   = [];
        $other = [];

        foreach ($entries as $entry) {
            if (($entry['content_type'] ?? null) === self::CONTENT_TYPE) {
                $cta[] = $entry;
            } else {
                $other[] = $entry;
            }
        }

        return array_merge($cta, $other);
    }
}
