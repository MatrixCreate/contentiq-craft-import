<?php

namespace matrixcreate\contentiqimporter\helpers;

/**
 * Pure decision for the sidebar widget sync: did importPage() actually write
 * the entry?
 *
 * importPage() can return `success: true` WITHOUT writing (a locked page, a
 * Testimonial adopted into the wrong section, an incomplete payload, an
 * unmapped content type — all flagged `skipped`). The widget must then report
 * the warnings and must NOT upsert the sync row, re-lock or acknowledge the
 * page: an ack for a page that was not written breaks the ack contract.
 *
 * Craft-free — unit tested without booting Craft.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.46.0
 */
class WidgetSyncGuard
{
    // Public Methods
    // =========================================================================

    /**
     * The JSON response for a skipped result, or null when the import wrote
     * the entry and the widget flow may continue.
     *
     * @param array $result The importPage() result.
     * @return array{success: false, error: string, warnings: string[], skipped: true}|null
     */
    public static function skippedResponse(array $result): ?array
    {
        if (empty($result['skipped'])) {
            return null;
        }

        $warnings = array_values(array_filter((array)($result['warnings'] ?? []), 'is_string'));

        return [
            'success'  => false,
            'error'    => $warnings !== [] ? implode(' ', $warnings) : 'Nothing was imported for this entry.',
            'warnings' => $warnings,
            'skipped'  => true,
        ];
    }
}
