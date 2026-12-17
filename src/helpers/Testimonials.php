<?php

namespace matrixcreate\contentiqimporter\helpers;

/**
 * Pure helpers for Testimonials page entries (export schema 1.10.0).
 *
 * A testimonial is ONE entry in the Testimonials section, written by its own
 * ContentIQ page (`document.content_type: "testimonials"`). It carries no
 * blocks and no body: its data is the entry-level `fields` object
 * (`quote`, `customer_name`, optional `rating`). The wire contract is frozen
 * in tests/fixtures/testimonials-contract.json; these helpers read it without
 * touching Craft so the decisions are unit-testable.
 *
 * Identity is `document.id` through `contentiq_entry_syncs.contentiq_page_id`
 * (there is no `shared_id` and no table of its own).
 *
 * Pure and Craft-free — safe to unit test without booting Craft.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.46.0
 */
class Testimonials
{
    // Constants
    // =========================================================================

    /** `document.content_type` of a testimonial page entry. */
    public const CONTENT_TYPE = 'testimonials';

    /** Craft section handle testimonial entries live in. */
    public const SECTION_HANDLE = 'testimonials';

    /** Craft entry type handle testimonial entries use. */
    public const ENTRY_TYPE_HANDLE = 'testimonial';

    /** Quote field handle (CKEditor). */
    public const FIELD_QUOTE = 'quote';

    /** Customer name field handle (plain text). */
    public const FIELD_CUSTOMER_NAME = 'customerName';

    /** Star rating field handle (Dropdown, option values '1'..'5' plus a blank). */
    public const FIELD_RATING = 'starRating';

    // Public Methods
    // =========================================================================

    /**
     * Whether a decoded single-page export is a testimonial page entry.
     *
     * @param array $pageData A decoded single-page export.
     * @return bool
     */
    public static function isTestimonialPage(array $pageData): bool
    {
        return ($pageData['document']['content_type'] ?? null) === self::CONTENT_TYPE;
    }

    /**
     * Turns the plain-text quote into the HTML the CKEditor field stores.
     *
     * HTML-escapes first (`<`, `>`, `&`), then a blank line (whitespace-only
     * lines count as blank) starts a new paragraph and a single newline becomes `<br>`. Quotes are left as typed
     * (CKEditor does not entity-encode them either). Blank input is ''.
     *
     * @param mixed $quote The `fields.quote` wire value.
     * @return string
     */
    public static function quoteHtml(mixed $quote): string
    {
        if (!is_string($quote)) {
            return '';
        }

        $text = trim(str_replace(["\r\n", "\r"], "\n", $quote));

        if ($text === '') {
            return '';
        }

        $paragraphs = [];

        foreach (preg_split('/\n\s*\n/', $text) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);

            if ($paragraph === '') {
                continue;
            }

            $escaped      = htmlspecialchars($paragraph, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $paragraphs[] = '<p>' . str_replace("\n", '<br>', $escaped) . '</p>';
        }

        return implode('', $paragraphs);
    }

    /**
     * The rating as the Dropdown option value ('1'..'5'), or null when the
     * wire carries none. The key is omitted on the wire when no rating is set;
     * anything outside 1..5 counts as absent rather than being guessed at.
     *
     * @param array $fields The entry-level `fields` object.
     * @return string|null
     */
    public static function rating(array $fields): ?string
    {
        $rating = $fields['rating'] ?? null;

        if (is_string($rating) && ctype_digit($rating)) {
            $rating = (int)$rating;
        }

        if (!is_int($rating) || $rating < 1 || $rating > 5) {
            return null;
        }

        return (string)$rating;
    }

    /**
     * The Craft field values a testimonial writes.
     *
     * `quote` and `customerName` are always written (`customerName` may be
     * ''). The rating follows "leave a stored rating alone": a wire rating is
     * written as '1'..'5'; with none, a NEW entry gets the blank option
     * explicitly (never the Dropdown's own default) and an UPDATE omits the
     * field entirely.
     *
     * @param array $fields The entry-level `fields` object.
     * @param bool  $isNew  Whether the entry is being created.
     * @return array<string, string>
     */
    public static function fieldValues(array $fields, bool $isNew): array
    {
        $customerName = $fields['customer_name'] ?? null;

        $values = [
            self::FIELD_QUOTE         => self::quoteHtml($fields['quote'] ?? null),
            self::FIELD_CUSTOMER_NAME => is_string($customerName) ? trim($customerName) : '',
        ];

        $rating = self::rating($fields);

        if ($rating !== null) {
            $values[self::FIELD_RATING] = $rating;
        } elseif ($isNew) {
            $values[self::FIELD_RATING] = '';
        }

        return $values;
    }

    /**
     * Whether the page has what the Craft entry requires: a non-blank trimmed
     * quote and title. ContentIQ never emits an incomplete testimonial; this
     * is the defensive twin so a malformed payload never creates an empty
     * entry.
     *
     * @param array $pageData A decoded single-page export.
     * @return bool
     */
    public static function isComplete(array $pageData): bool
    {
        $quote = $pageData['fields']['quote'] ?? null;
        $title = $pageData['document']['title'] ?? null;

        return is_string($quote) && trim($quote) !== ''
            && is_string($title) && trim($title) !== '';
    }

    /**
     * Whether a `collection_listing` block lists the testimonials collection
     * (and so becomes the Testimonials block, not a Collection Listing).
     *
     * @param array $fields A raw collection_listing block's `fields`.
     * @return bool
     */
    public static function isListing(array $fields): bool
    {
        $collection = $fields['collection'] ?? null;

        return is_string($collection) && trim($collection) === self::CONTENT_TYPE;
    }

    /**
     * The batch pull's `skipped_pages` as report lines: the Ready testimonials
     * ContentIQ did not emit because the Quote or title is blank. Reported,
     * never imported and never acknowledged. Tolerates a missing or malformed
     * key (an importer talking to an older ContentIQ never sees it).
     *
     * @param array $decoded The decoded batch export envelope.
     * @return string[]
     */
    public static function skippedWarnings(array $decoded): array
    {
        $warnings = [];

        foreach (is_array($decoded['skipped_pages'] ?? null) ? $decoded['skipped_pages'] : [] as $skipped) {
            if (!is_array($skipped)) {
                continue;
            }

            $title = is_string($skipped['title'] ?? null) ? trim($skipped['title']) : '';
            $label = $title !== '' ? "'{$title}'" : 'untitled';
            $id    = isset($skipped['id']) && is_numeric($skipped['id']) ? ' (page ' . (int)$skipped['id'] . ')' : '';

            $warnings[] = "Testimonial {$label}{$id} was not imported — it needs a Quote and a title in ContentiQ.";
        }

        return $warnings;
    }
}
