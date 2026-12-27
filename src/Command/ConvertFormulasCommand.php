<?php

namespace App\Command;

use App\Service\Formula\FormulaConversionResult;
use App\Service\Formula\FormulaConverter;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class ConvertFormulasCommand extends Command
{
    public function __construct(
        private Connection $connection,
        private FormulaConverter $formulaConverter
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('myddleware:convert-formulas')
            ->setDescription('Convert the PHP formulas of the rules and workflows into the formula expression language')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Display the conversions without any change in the database')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Display also the formulas which don\'t change')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$input->getOption('dry-run')) {
            $io->error('Only the simulation is available for now, please use the option --dry-run.');

            return Command::INVALID;
        }

        $totals = [
            FormulaConversionResult::IDENTICAL => 0,
            FormulaConversionResult::CONVERTED => 0,
            FormulaConversionResult::MANUAL => 0,
        ];
        foreach ($this->getFormulas() as $row) {
            $result = $this->formulaConverter->convert($row['formula']);
            ++$totals[$result->status];
            if (
                FormulaConversionResult::IDENTICAL === $result->status
                && null === $result->message
                && !$input->getOption('all')
            ) {
                continue;
            }

            $color = FormulaConversionResult::MANUAL === $result->status ? 'error' : 'info';
            $io->writeln('<'.$color.'>['.strtoupper($result->status).']</'.$color.'> '.OutputFormatter::escape(
                $row['type'].' "'.$row['name'].'"'.($row['deleted'] ? ' (deleted)' : '').' - '.$row['detail'].' - id '.$row['id']
            ));
            $io->writeln('  Before : '.OutputFormatter::escape($row['formula']));
            if (null !== $result->formula) {
                $io->writeln('  After  : '.OutputFormatter::escape($result->formula));
            }
            if (null !== $result->message) {
                $io->writeln('  Note   : '.OutputFormatter::escape($result->message));
            }
            $io->newLine();
        }

        $io->table(['Status', 'Formulas'], [
            ['Identical', $totals[FormulaConversionResult::IDENTICAL]],
            ['Converted automatically', $totals[FormulaConversionResult::CONVERTED]],
            ['To review manually', $totals[FormulaConversionResult::MANUAL]],
        ]);
        $io->note('Simulation only: the database has not been changed.');

        return Command::SUCCESS;
    }

    private function getFormulas(): iterable
    {
        yield from $this->connection->iterateAssociative(
            "SELECT 'Rule' type, rule.id, rule.name, rule.deleted, CONCAT('field ', rulefield.target_field_name) detail, rulefield.formula
            FROM rulefield
                INNER JOIN rule ON rule.id = rulefield.rule_id
            WHERE rulefield.formula IS NOT NULL AND rulefield.formula != ''
            ORDER BY rule.name, rulefield.id"
        );
        yield from $this->connection->iterateAssociative(
            "SELECT 'Workflow' type, workflow.id, workflow.name, workflow.deleted, 'condition' detail, workflow.`condition` formula
            FROM workflow
            WHERE workflow.`condition` != ''
            ORDER BY workflow.name"
        );
    }
}
