<?php

namespace App\Entity;

use DateTime;
use Doctrine\ORM\Mapping as ORM;

/**
 * Formulas replaced by FormulaMigrator, which reads and writes this table in SQL.
 * The entity is required, otherwise doctrine:schema:update would delete the table.
 */
#[ORM\Entity]
#[ORM\Table(name: 'formula_backup')]
class FormulaBackup
{
    #[ORM\Column(name: 'id', type: 'integer')]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    private int $id;

    /** rule or workflow */
    #[ORM\Column(name: 'object_type', type: 'string', length: 20, nullable: false)]
    private string $objectType;

    #[ORM\Column(name: 'object_id', type: 'string', length: 255, nullable: false)]
    private string $objectId;

    /** Target field, empty for a workflow */
    #[ORM\Column(name: 'field_name', type: 'text', nullable: false)]
    private string $fieldName;

    #[ORM\Column(name: 'old_formula', type: 'text', nullable: false)]
    private string $oldFormula;

    #[ORM\Column(name: 'new_formula', type: 'text', nullable: false)]
    private string $newFormula;

    #[ORM\Column(name: 'date_created', type: 'datetime', nullable: false)]
    private DateTime $dateCreated;
}
