<?php

namespace matrixcreate\contentiqimporter\migrations;

use craft\db\Migration;

/**
 * Adds the re-key note to contentiq_asset_syncs: the key the importer itself
 * set on a row, and the element it set it for. A copy re-keyed once can then
 * be followed when its file moves again, although it is older than that move.
 *
 * Both nullable, and no backfill: a row with no note keeps the date rule.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.48.0
 */
class m261225_000001_add_rekey_note_to_asset_syncs extends Migration
{
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        if (!$this->db->columnExists('{{%contentiq_asset_syncs}}', 'rekeyed_key')) {
            $this->addColumn('{{%contentiq_asset_syncs}}', 'rekeyed_key', $this->string(255)->null()->after('element_id'));
        }

        if (!$this->db->columnExists('{{%contentiq_asset_syncs}}', 'rekeyed_element_id')) {
            $this->addColumn('{{%contentiq_asset_syncs}}', 'rekeyed_element_id', $this->integer()->null()->after('rekeyed_key'));
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $this->dropColumn('{{%contentiq_asset_syncs}}', 'rekeyed_element_id');
        $this->dropColumn('{{%contentiq_asset_syncs}}', 'rekeyed_key');

        return true;
    }
}
