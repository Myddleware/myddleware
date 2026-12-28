<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Myddleware 4.4.1: indexes used by the document list, sorted by creation date.
 *
 * - (global_status, deleted) is replaced by (global_status, deleted, date_created)
 * - (rule_id) is replaced by (rule_id, deleted, date_created)
 * - (deleted, date_created) is added
 *
 * The replaced indexes are the first columns of the new ones, so the new ones can serve the same queries,
 * and the foreign key on rule_id is still covered.
 * "doctrine:schema:update" never removes the index on rule_id, which Doctrine generates for the foreign key.
 *
 * Only the missing changes are applied, so the migration can be re-run safely.
 */
final class Version20261228120000 extends AbstractMigration
{
    // Same names and columns as the mapping of the entity Document
    private const NEW_INDEXES = [
        'index_gbstatus_date' => 'global_status,deleted,date_created',
        'index_rule_date' => 'rule_id,deleted,date_created',
        'index_deleted_date' => 'deleted,date_created',
    ];

    private const REPLACED_INDEXES = ['global_status,deleted', 'rule_id'];

    public function getDescription(): string
    {
        return 'Myddleware 4.4.1: indexes of the table document for the search by creation date';
    }

    public function isTransactional(): bool
    {
        // MySQL DDL statements commit implicitly
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform,
            'This migration can only be executed on MySQL / MariaDB.'
        );

        // index name => columns
        $indexes = $this->connection->fetchAllKeyValue(
            "SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',')
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document' AND NON_UNIQUE = 1
             GROUP BY INDEX_NAME"
        );

        $changes = [];
        foreach (self::NEW_INDEXES as $name => $columns) {
            if (!isset($indexes[$name])) {
                $changes[] = sprintf('ADD INDEX `%s` (`%s`)', $name, str_replace(',', '`, `', $columns));
            }
        }
        // Search by columns because the name can be different in the old databases
        foreach ($indexes as $name => $columns) {
            if (in_array($columns, self::REPLACED_INDEXES, true)) {
                $changes[] = sprintf('DROP INDEX `%s`', $name);
            }
        }

        if (empty($changes)) {
            $this->write('The indexes of the table document are already up to date, skipped.');

            return;
        }

        // Only one statement, so the foreign key on rule_id is always covered by an index
        $sql = 'ALTER TABLE `document` '.implode(', ', $changes);
        $this->write(sprintf('  [%s] %s (can be long on big tables)...', date('H:i:s'), $sql));
        $this->connection->executeStatement($sql);
        $this->write(sprintf('<info>  [%s] Indexes of the table document updated.</info>', date('H:i:s')));
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The indexes of the table document are part of the 4.4.1 mapping.');
    }
}
