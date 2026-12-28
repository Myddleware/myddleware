<?php

namespace App\Doctrine;

use App\Service\Formula\FormulaMigrator;

/**
 * Migration which needs the formula migrator, given by FormulaMigrationFactory.
 */
interface FormulaMigrationInterface
{
    public function setFormulaMigrator(FormulaMigrator $formulaMigrator): void;
}
