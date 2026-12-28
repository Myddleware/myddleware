<?php

namespace App\Service\Formula;

use Doctrine\DBAL\Connection;

/**
 * Convert the PHP formulas stored in the database into the formula expression language.
 * The previous formulas are saved in the table formula_backup.
 */
class FormulaMigrator
{
    private const RULE = 'rule';
    private const WORKFLOW = 'workflow';

    public function __construct(
        private Connection $connection,
        private FormulaConverter $formulaConverter
    ) {
    }

    /**
     * @return iterable<array{0: array<string, mixed>, 1: FormulaConversionResult}>
     */
    public function getConversions(): iterable
    {
        foreach ($this->getFormulas() as $row) {
            yield [$row, $this->formulaConverter->convert($row['formula'])];
        }
    }

    public function getLabel(array $row): string
    {
        return ucfirst($row['type']).' "'.$row['name'].'"'.($row['deleted'] ? ' (deleted)' : '')
            .(self::RULE === $row['type'] ? ' - field '.$row['field_name'] : ' - condition').' - id '.$row['object_id'];
    }

    /**
     * Can be run several times: the formulas already converted aren't modified.
     * The formulas which can't be converted are kept and displayed.
     *
     * @param callable(string): void $write
     */
    public function migrate(callable $write): void
    {
        // Before the transaction because MySQL commits it when a table is created
        $this->createBackupTable();

        $converted = 0;
        $manual = [];
        $this->connection->transactional(function () use (&$converted, &$manual): void {
            foreach ($this->getConversions() as [$row, $result]) {
                if (FormulaConversionResult::MANUAL === $result->status) {
                    $manual[] = $this->getLabel($row).' : '.$row['formula'].' => '.$result->message;
                }
                if (FormulaConversionResult::CONVERTED !== $result->status) {
                    continue;
                }
                $this->connection->insert('formula_backup', [
                    'object_type' => $row['type'],
                    'object_id' => $row['object_id'],
                    'field_name' => $row['field_name'],
                    'old_formula' => $row['formula'],
                    'new_formula' => $result->formula,
                    'date_created' => date('Y-m-d H:i:s'),
                ]);
                $this->updateFormula($row, $result->formula);
                ++$converted;
            }
        });

        $write($converted.' formula(s) converted, the previous ones are saved in the table formula_backup.');
        if (!empty($manual)) {
            $write(count($manual).' formula(s) can\'t be converted. They have not been changed and will fail until they are corrected:');
            foreach ($manual as $message) {
                $write('  - '.$message);
            }
        }
    }

    /**
     * Put back the previous formulas, except if they have been modified since the conversion.
     *
     * @param callable(string): void $write
     */
    public function restore(callable $write): void
    {
        if (!$this->tableExists('formula_backup')) {
            $write('No formula to restore.');

            return;
        }

        $restored = 0;
        $skipped = [];
        $this->connection->transactional(function () use (&$restored, &$skipped): void {
            // The id of rulefield can't be used because it changes each time the rule is saved
            $formulas = [];
            foreach ($this->getFormulas() as $row) {
                $formulas[$row['type']][$row['object_id']][$row['field_name']][] = $row;
            }
            foreach ($this->connection->fetchAllAssociative('SELECT * FROM formula_backup ORDER BY id DESC') as $backup) {
                $found = false;
                foreach ($formulas[$backup['object_type']][$backup['object_id']][$backup['field_name']] ?? [] as $row) {
                    if ($row['formula'] === $backup['new_formula']) {
                        $this->updateFormula($row, $backup['old_formula']);
                        $found = true;
                    }
                }
                if ($found) {
                    $this->connection->delete('formula_backup', ['id' => $backup['id']]);
                    ++$restored;
                } else {
                    $skipped[] = $backup['object_type'].' '.$backup['object_id'].' '.$backup['field_name'].' : '.$backup['old_formula'];
                }
            }
        });

        $write($restored.' formula(s) restored.');
        if (!empty($skipped)) {
            $write(count($skipped).' formula(s) not restored because they have been modified or deleted since. They are kept in the table formula_backup:');
            foreach ($skipped as $message) {
                $write('  - '.$message);
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getFormulas(): array
    {
        $formulas = [];
        // The tables can be missing when the migration is run on an old database
        if ($this->tableExists('rulefield')) {
            $formulas = $this->connection->fetchAllAssociative(
                "SELECT 'rule' type, rulefield.id, rule.id object_id, rulefield.target_field_name field_name, rule.name, rule.deleted, rulefield.formula
                FROM rulefield
                    INNER JOIN rule ON rule.id = rulefield.rule_id
                WHERE rulefield.formula IS NOT NULL AND rulefield.formula != ''
                ORDER BY rule.name, rulefield.id"
            );
        }
        if ($this->tableExists('workflow')) {
            array_push($formulas, ...$this->connection->fetchAllAssociative(
                "SELECT 'workflow' type, workflow.id, workflow.id object_id, '' field_name, workflow.name, workflow.deleted, workflow.`condition` formula
                FROM workflow
                WHERE workflow.`condition` != ''
                ORDER BY workflow.name"
            ));
        }

        return $formulas;
    }

    private function updateFormula(array $row, string $formula): void
    {
        $this->connection->executeStatement(
            self::WORKFLOW === $row['type'] ? 'UPDATE workflow SET `condition` = ? WHERE id = ?' : 'UPDATE rulefield SET formula = ? WHERE id = ?',
            [$formula, $row['id']]
        );
    }

    private function tableExists(string $table): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        );
    }

    // Same definition as the entity FormulaBackup: the migrations are run before doctrine:schema:update
    private function createBackupTable(): void
    {
        if ($this->tableExists('formula_backup')) {
            return;
        }
        $this->connection->executeStatement(
            'CREATE TABLE formula_backup (
                id INT AUTO_INCREMENT NOT NULL,
                object_type VARCHAR(20) NOT NULL,
                object_id VARCHAR(255) NOT NULL,
                field_name LONGTEXT NOT NULL,
                old_formula LONGTEXT NOT NULL,
                new_formula LONGTEXT NOT NULL,
                date_created DATETIME NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE = InnoDB'
        );
    }
}
