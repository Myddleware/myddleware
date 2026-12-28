<?php

namespace App\Doctrine;

use App\Service\Formula\FormulaMigrator;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Version\MigrationFactory;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * The migrations aren't services, so they can't receive any service in their constructor.
 */
#[AsDecorator('doctrine.migrations.migrations_factory')]
class FormulaMigrationFactory implements MigrationFactory
{
    public function __construct(
        #[AutowireDecorated] private MigrationFactory $migrationFactory,
        #[AutowireServiceClosure(FormulaMigrator::class)] private \Closure $formulaMigrator
    ) {
    }

    public function createVersion(string $migrationClassName): AbstractMigration
    {
        $migration = $this->migrationFactory->createVersion($migrationClassName);
        if ($migration instanceof FormulaMigrationInterface) {
            $migration->setFormulaMigrator(($this->formulaMigrator)());
        }

        return $migration;
    }
}
