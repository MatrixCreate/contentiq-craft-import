<?php

namespace matrixcreate\contentiqimporter\migrations;

use craft\db\Migration;

/**
 * Installation migration for the ContentIQ plugin.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.1.0
 */
class Install extends Migration
{
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $this->_createImportRunsTable();
        $this->_createSyncPagesTable();
        $this->_createEntrySyncsTable();
        $this->_createOfficeSyncsTable();
        $this->_createGlobalsSyncTable();
        $this->_createAssetSyncsTable();
        $this->_createCtaSyncsTable();
        $this->_createSharedCtaSyncsTable();
        $this->_createCardSyncsTable();
        $this->_createBlockSyncsTable();

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%contentiq_block_syncs}}');
        $this->dropTableIfExists('{{%contentiq_card_syncs}}');
        $this->dropTableIfExists('{{%contentiq_shared_cta_syncs}}');
        $this->dropTableIfExists('{{%contentiq_cta_syncs}}');
        $this->dropTableIfExists('{{%contentiq_asset_syncs}}');
        $this->dropTableIfExists('{{%contentiq_globals_sync}}');
        $this->dropTableIfExists('{{%contentiq_office_syncs}}');
        $this->dropTableIfExists('{{%contentiq_entry_syncs}}');
        $this->dropTableIfExists('{{%contentiq_sync_pages}}');
        $this->dropTableIfExists('{{%contentiq_import_runs}}');

        return true;
    }

    // Private Methods
    // =========================================================================

    /**
     * Creates the contentiq_import_runs table.
     *
     * @return void
     */
    private function _createImportRunsTable(): void
    {
        $this->createTable('{{%contentiq_import_runs}}', [
            'id'           => $this->primaryKey(),
            'importedBy'   => $this->integer()->null(),
            'filename'     => $this->string(255)->notNull(),
            'type'         => $this->string(10)->notNull()->defaultValue('single'),
            'source'       => $this->string(16)->notNull()->defaultValue('api'),
            'pageCount'    => $this->integer()->notNull()->defaultValue(0),
            'imageCount'   => $this->integer()->notNull()->defaultValue(0),
            'status'       => $this->string(20)->notNull()->defaultValue('success'),
            'phase'        => $this->string(16)->notNull()->defaultValue('done'),
            'step'         => $this->string(16)->null(),
            'options'      => $this->text()->null(),
            'globals'      => $this->mediumText()->null(),
            'state'        => $this->text()->null(),
            'result'       => $this->longText()->null(),
            'error'        => $this->text()->null(),
            'heartbeat'    => $this->dateTime()->null(),
            'queueJobId'   => $this->integer()->null(),
            'dateFinished' => $this->dateTime()->null(),
            'dateCreated'  => $this->dateTime()->notNull(),
            'dateUpdated'  => $this->dateTime()->notNull(),
            'uid'          => $this->uid(),
        ]);

        $this->addForeignKey(
            null,
            '{{%contentiq_import_runs}}',
            'importedBy',
            '{{%users}}',
            'id',
            'SET NULL',
        );

        $this->createIndex(null, '{{%contentiq_import_runs}}', ['dateCreated']);
        $this->createIndex(null, '{{%contentiq_import_runs}}', ['phase']);
    }

    /**
     * Creates the contentiq_sync_pages table — one row per page in a run,
     * the checkpoint a resumed run reads instead of re-decoding the whole
     * export. See SyncPlanner and SyncRunService.
     *
     * @return void
     */
    private function _createSyncPagesTable(): void
    {
        $this->createTable('{{%contentiq_sync_pages}}', [
            'id'                => $this->primaryKey(),
            'run_id'            => $this->integer()->notNull(),
            'position'          => $this->integer()->notNull(),
            'contentiq_page_id' => $this->integer()->null(),
            'slug'              => $this->string(255)->notNull()->defaultValue(''),
            'parent_slug'       => $this->string(255)->null(),
            'depth'             => $this->integer()->notNull()->defaultValue(0),
            'is_homepage'       => $this->boolean()->notNull()->defaultValue(false),
            'content_type'      => $this->string(64)->null(),
            'duplicate_slug'    => $this->boolean()->notNull()->defaultValue(false),
            'payload'           => $this->mediumText()->null(),
            'status'            => $this->string(24)->notNull()->defaultValue('pending'),
            'entry_id'          => $this->integer()->null(),
            'result'            => $this->mediumText()->null(),
            'postpass_done'     => $this->boolean()->notNull()->defaultValue(false),
            'acked_at'          => $this->dateTime()->null(),
            'locked_at'         => $this->dateTime()->null(),
            'dateCreated'       => $this->dateTime()->notNull(),
            'dateUpdated'       => $this->dateTime()->notNull(),
            'uid'               => $this->uid(),
        ]);

        $this->addForeignKey(
            null,
            '{{%contentiq_sync_pages}}',
            'run_id',
            '{{%contentiq_import_runs}}',
            'id',
            'CASCADE',
        );

        $this->createIndex(null, '{{%contentiq_sync_pages}}', ['run_id', 'position']);
        $this->createIndex(null, '{{%contentiq_sync_pages}}', ['run_id', 'status']);
        $this->createIndex(null, '{{%contentiq_sync_pages}}', ['run_id', 'slug']);
    }

    /**
     * Creates the contentiq_entry_syncs table for per-entry sync tracking.
     *
     * @return void
     */
    private function _createEntrySyncsTable(): void
    {
        $this->createTable('{{%contentiq_entry_syncs}}', [
            'element_id'        => $this->integer()->notNull(),
            'locked'            => $this->boolean()->notNull()->defaultValue(false),
            'synced_at'         => $this->dateTime()->null(),
            'notes'             => $this->text(),
            'contentiq_page_id' => $this->integer()->null(),
            'sort_order'        => $this->integer()->null(),
            'PRIMARY KEY([[element_id]])',
        ]);

        $this->addForeignKey(
            null,
            '{{%contentiq_entry_syncs}}',
            'element_id',
            '{{%elements}}',
            'id',
            'CASCADE',
        );

        // Non-unique — maps a ContentIQ page id to its Craft entry so
        // findExistingEntry() can resolve by stable id instead of slug.
        $this->createIndex(null, '{{%contentiq_entry_syncs}}', ['contentiq_page_id']);
    }

    /**
     * Creates the contentiq_globals_sync table (single-row lock state).
     *
     * @return void
     */
    private function _createGlobalsSyncTable(): void
    {
        $this->createTable('{{%contentiq_globals_sync}}', [
            'id'        => $this->primaryKey(),
            'locked'    => $this->boolean()->notNull()->defaultValue(true),
            'synced_at' => $this->dateTime()->null(),
            'notes'     => $this->text()->null(),
        ]);
    }

    /**
     * Creates the contentiq_office_syncs table (office id → element id map).
     *
     * @return void
     */
    private function _createOfficeSyncsTable(): void
    {
        $this->createTable('{{%contentiq_office_syncs}}', [
            'id'          => $this->primaryKey(),
            'office_id'   => $this->integer()->notNull(),
            'element_id'  => $this->integer()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
        ]);

        $this->createIndex(null, '{{%contentiq_office_syncs}}', ['office_id'], true);

        // Single-claim guard: one office entry may be mapped by at most one wire
        // office id — a double-claim bug then explodes loudly rather than persisting.
        $this->createIndex(null, '{{%contentiq_office_syncs}}', ['element_id'], true);

        $this->addForeignKey(
            null,
            '{{%contentiq_office_syncs}}',
            'element_id',
            '{{%elements}}',
            'id',
            'CASCADE',
        );
    }

    /**
     * Creates the contentiq_asset_syncs table (image key → element id map).
     *
     * @return void
     */
    private function _createAssetSyncsTable(): void
    {
        $this->createTable('{{%contentiq_asset_syncs}}', [
            'id'                 => $this->primaryKey(),
            'image_key'          => $this->string(255)->notNull(),
            'element_id'         => $this->integer()->notNull(),
            // Note of a re-key: the key it set, and the element it set it for.
            'rekeyed_key'        => $this->string(255)->null(),
            'rekeyed_element_id' => $this->integer()->null(),
            // sha256 of the file as downloaded, to notice a replaced one.
            'source_sha256'      => $this->string(64)->null(),
            'dateCreated'        => $this->dateTime()->notNull(),
            'dateUpdated'        => $this->dateTime()->notNull(),
        ]);

        $this->createIndex(null, '{{%contentiq_asset_syncs}}', ['image_key'], true);

        $this->addForeignKey(
            null,
            '{{%contentiq_asset_syncs}}',
            'element_id',
            '{{%elements}}',
            'id',
            'CASCADE',
        );
    }

    /**
     * Creates the contentiq_cta_syncs table ((page_id, block_id) → element id map).
     *
     * @return void
     */
    private function _createCtaSyncsTable(): void
    {
        $this->createTable('{{%contentiq_cta_syncs}}', [
            'id'          => $this->primaryKey(),
            'page_id'     => $this->integer()->notNull(),
            'block_id'    => $this->string(255)->notNull(),
            'element_id'  => $this->integer()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
        ]);

        $this->createIndex(null, '{{%contentiq_cta_syncs}}', ['page_id', 'block_id'], true);

        $this->addForeignKey(
            null,
            '{{%contentiq_cta_syncs}}',
            'element_id',
            '{{%elements}}',
            'id',
            'CASCADE',
        );
    }

    /**
     * Creates the contentiq_shared_cta_syncs table (shared_id → shared Call to Action entry).
     *
     * @return void
     */
    private function _createSharedCtaSyncsTable(): void
    {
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
    }

    /**
     * Creates the contentiq_card_syncs table ((page_id, block_id, position) → element id map).
     *
     * @return void
     */
    private function _createCardSyncsTable(): void
    {
        $this->createTable('{{%contentiq_card_syncs}}', [
            'id'          => $this->primaryKey(),
            'page_id'     => $this->integer()->notNull(),
            'block_id'    => $this->string(255)->notNull(),
            'position'    => $this->integer()->notNull(),
            'element_id'  => $this->integer()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid'         => $this->uid(),
        ]);

        $this->createIndex(null, '{{%contentiq_card_syncs}}', ['page_id', 'block_id', 'position'], true);

        $this->addForeignKey(
            null,
            '{{%contentiq_card_syncs}}',
            'element_id',
            '{{%elements}}',
            'id',
            'CASCADE',
        );
    }

    /**
     * Creates the contentiq_block_syncs table ((owner_element_id, block_id) → nested element id map).
     *
     * @return void
     */
    private function _createBlockSyncsTable(): void
    {
        $this->createTable('{{%contentiq_block_syncs}}', [
            'id'                => $this->primaryKey(),
            'owner_element_id'  => $this->integer()->notNull(),
            'block_id'          => $this->string(255)->notNull(),
            'nested_element_id' => $this->integer()->notNull(),
            'dateCreated'       => $this->dateTime()->notNull(),
            'dateUpdated'       => $this->dateTime()->notNull(),
        ]);

        $this->createIndex(null, '{{%contentiq_block_syncs}}', ['owner_element_id', 'block_id'], true);

        $this->addForeignKey(
            null,
            '{{%contentiq_block_syncs}}',
            'nested_element_id',
            '{{%elements}}',
            'id',
            'CASCADE',
        );

        $this->addForeignKey(
            null,
            '{{%contentiq_block_syncs}}',
            'owner_element_id',
            '{{%elements}}',
            'id',
            'CASCADE',
        );
    }
}
