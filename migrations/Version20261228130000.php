<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\FormulaMigrationInterface;
use App\Service\Formula\FormulaMigrator;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Myddleware 4.4.1: the formulas of the rules and the conditions of the workflows are not executed as PHP code
 * anymore (eval), they are converted into the formula expression language.
 *
 * The previous formulas are saved in the table formula_backup and are put back by down().
 * The formulas which can't be converted are not changed, they are listed in the output.
 *
 * To see the changes before the migration: php bin/console myddleware:convert-formulas --dry-run
 */
final class Version20261228130000 extends AbstractMigration implements FormulaMigrationInterface
{
    private FormulaMigrator $formulaMigrator;

    public function setFormulaMigrator(FormulaMigrator $formulaMigrator): void
    {
        $this->formulaMigrator = $formulaMigrator;
    }

    public function getDescription(): string
    {
        return 'Myddleware 4.4.1: convert the PHP formulas into the formula expression language, with a backup';
    }

    public function isTransactional(): bool
    {
        // The migrator creates the backup table, then manages its own transaction
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform,
            'This migration can only be executed on MySQL / MariaDB.'
        );

        $this->formulaMigrator->migrate($this->write(...));
    }

    public function down(Schema $schema): void
    {
        $this->formulaMigrator->restore($this->write(...));
    }
}
