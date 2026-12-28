<?php

namespace App\Command;

use App\Service\Formula\FormulaConversionResult;
use App\Service\Formula\FormulaMigrator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class ConvertFormulasCommand extends Command
{
    public function __construct(
        private FormulaMigrator $formulaMigrator
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('myddleware:convert-formulas')
            ->setDescription('Convert the PHP formulas of the rules and workflows into the formula expression language')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Display the conversions without any change in the database')
            ->addOption('restore', null, InputOption::VALUE_NONE, 'Put back the PHP formulas saved before the conversion')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Display also the formulas which don\'t change')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$input->getOption('dry-run')) {
            $write = static fn (string $message) => $io->writeln(OutputFormatter::escape($message));
            if ($input->getOption('restore')) {
                $this->formulaMigrator->restore($write);
            } else {
                $this->formulaMigrator->migrate($write);
            }

            return Command::SUCCESS;
        }
        if ($input->getOption('restore')) {
            $io->error('The options --dry-run and --restore can\'t be used together.');

            return Command::INVALID;
        }

        $totals = [
            FormulaConversionResult::IDENTICAL => 0,
            FormulaConversionResult::CONVERTED => 0,
            FormulaConversionResult::MANUAL => 0,
        ];
        foreach ($this->formulaMigrator->getConversions() as [$row, $result]) {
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
                $this->formulaMigrator->getLabel($row)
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
}
