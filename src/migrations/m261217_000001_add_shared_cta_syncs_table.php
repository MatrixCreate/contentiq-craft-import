<?php

namespace matrixcreate\contentiqimporter\migrations;

use craft\db\Migration;

/**
 * Adds the contentiq_shared_cta_syncs table: maps a shared Call to Action id
 * (ContentIQ `shared_id`, e.g. "cta-page-101") to the one `callsToAction`
 * entry that serves every page linking to it.
 *
 * Deliberately NOT contentiq_cta_syncs: that table means per-page ownership,
 * keyed on (page_id, block_id). Shared entries live in their own key space so a
 * per-page CTA can never adopt or overwrite one (amendment 7). The Call to
 * Action page import and a host block's create-if-missing write the SAME row.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.45.0
 */
class m261217_000001_add_shared_cta_syncs_table extends Migration
{
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        if ($this->db->tableExists('{{%contentiq_shared_cta_syncs}}')) {
            return true;
        }

        $this->createTable('{{%contentiq_shared_cta_syncs}}', [
            'id'          => $this->primaryKey(),
            'shared_id'   => $this->string(255)->notNull(),
            'entry_id'    => $this->integer()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid'         => $this->uid(),
        ]);

        $this->createIndex(null, '{{%contentiq_shared_cta_syncs}}', ['shared_id'], true);

        $this->addForeignKey(
            null,
            '{{%contentiq_shared_cta_syncs}}',
            'entry_id',
            '{{%elements}}',
            'id',
            'CASCADE',
        );

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%contentiq_shared_cta_syncs}}');

        return true;
    }
}
