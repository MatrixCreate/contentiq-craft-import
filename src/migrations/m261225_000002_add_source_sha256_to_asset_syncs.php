<?php

namespace matrixcreate\contentiqimporter\migrations;

use craft\db\Migration;

/**
 * Adds contentiq_asset_syncs.source_sha256: the sha256 of the file as it was
 * downloaded, before Craft saved it. A file replaced in ContentiQ is then
 * noticed, although Craft's own copy need not match it byte for byte.
 *
 * Nullable, and no backfill: a row with no record is judged by its dates.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.48.0
 */
class m261225_000002_add_source_sha256_to_asset_syncs extends Migration
{
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        if (!$this->db->columnExists('{{%contentiq_asset_syncs}}', 'source_sha256')) {
            $this->addColumn('{{%contentiq_asset_syncs}}', 'source_sha256', $this->string(64)->null()->after('rekeyed_element_id'));
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $this->dropColumn('{{%contentiq_asset_syncs}}', 'source_sha256');

        return true;
    }
}
