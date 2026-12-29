<?php

namespace App\Command;

use App\Manager\JobManager;
use App\Manager\RuleManager;
use App\Repository\RuleRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Create the deletion documents of records already deleted in the source application.
 *
 * The source application isn't read. The documents are only created (status New): they are sent to the target
 * application by the next synchronisation of the rule.
 */
class DeleteRecordCommand extends Command
{
    public function __construct(
        private readonly JobManager $jobManager,
        private readonly RuleManager $ruleManager,
        private readonly RuleRepository $ruleRepository,
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('myddleware:deleterecord')
            ->setDescription('Create the deletion documents of a list of source records')
            ->addArgument('ruleId', InputArgument::REQUIRED, 'Id of the rule which sent the records')
            ->addArgument('sourceIds', InputArgument::OPTIONAL, 'Source ids separated by comma, eg : 1256,4587')
            ->addOption('file', 'f', InputOption::VALUE_REQUIRED, 'File containing the source ids, one per line (or separated by comma)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Display what would be done without creating any document')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ruleId = $input->getArgument('ruleId');

        $rule = $this->ruleRepository->findOneBy(['id' => $ruleId, 'deleted' => false]);
        if (null === $rule) {
            $io->error('The rule '.$ruleId.' doesn\'t exist or is deleted.');

            return Command::FAILURE;
        }

        $list = (string) $input->getArgument('sourceIds');
        $file = $input->getOption('file');
        // The option can be forgotten: myddleware:deleterecord <ruleId> ids.txt
        if (null === $file && is_file($list)) {
            $file = $list;
            $list = '';
        }
        if (null !== $file) {
            if (!is_file($file) || !is_readable($file)) {
                $io->error('The file '.$file.' can\'t be read.');

                return Command::FAILURE;
            }
            $list .= "\n".$this->readFile($file);
        }
        $sourceIds = array_values(array_unique(preg_split('/[\s,;"]+/u', $list, -1, PREG_SPLIT_NO_EMPTY) ?: []));
        if (empty($sourceIds)) {
            $io->error('No source id. Add them to the command or use the option --file.');

            return Command::FAILURE;
        }

        $io->writeln('Rule "'.$rule->getName().'": '.count($sourceIds).' source id(s).');
        $dryRun = $input->getOption('dry-run');
        if (!$dryRun) {
            $job = $this->jobManager->initJob('deleterecord '.$ruleId.' ('.count($sourceIds).' records)');
            if (false === $job['success']) {
                $io->error($job['message']);

                return Command::FAILURE;
            }
            $this->ruleManager->setJobId($this->jobManager->getId());
        }

        $counters = ['created' => 0, 'skipped' => 0, 'error' => 0];
        try {
            $this->ruleManager->setRule($ruleId);
            // Every field of the rule has to exist in the document
            $emptyFields = array_fill_keys($this->ruleManager->getSourceFields() ?: [], '');

            foreach ($sourceIds as $sourceId) {
                if ($this->isAlreadyDeleted($ruleId, $sourceId)) {
                    ++$counters['skipped'];
                    $io->writeln($sourceId.' : skipped, a deletion document already exists');
                    continue;
                }
                if (!$dryRun) {
                    $documents = $this->ruleManager->generateDocuments($sourceId, false, ['values' => array_merge($emptyFields, [
                        'id' => $sourceId,
                        'date_modified' => gmdate('Y-m-d H:i:s'),
                        'myddleware_deletion' => true,
                    ])]);
                    if (!empty($documents->error)) {
                        ++$counters['error'];
                        $io->writeln($sourceId.' : <error>'.$documents->error.'</error>');
                        continue;
                    }
                }
                ++$counters['created'];
                $io->writeln($sourceId.' : '.($dryRun ? 'to be created' : 'document '.$documents[0]->id));
            }
        } finally {
            if (!$dryRun) {
                $this->jobManager->closeJob();
            }
        }

        $summary = $counters['created'].($dryRun ? ' document(s) to be created, ' : ' document(s) created, ')
            .$counters['skipped'].' skipped, '.$counters['error'].' error(s).';
        if ($counters['error'] > 0) {
            $io->error($summary);

            return Command::FAILURE;
        }
        $io->success($summary);

        return Command::SUCCESS;
    }

    /**
     * Content of the file in UTF-8, without the BOM added by some editors.
     * The files created by PowerShell (Get-Content ... > ids.txt) are in UTF-16.
     */
    private function readFile(string $file): string
    {
        $content = file_get_contents($file);
        if (str_starts_with($content, "\xFF\xFE")) {
            return mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($content, "\xFE\xFF")) {
            return mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16BE');
        }
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        return mb_check_encoding($content, 'UTF-8') ? $content : mb_convert_encoding($content, 'UTF-8', 'ISO-8859-1');
    }

    /**
     * The command can be run again with the same list: nothing is created if the last document is already a deletion.
     */
    private function isAlreadyDeleted(string $ruleId, string $sourceId): bool
    {
        return 'D' === $this->connection->fetchOne(
            "SELECT type FROM document
             WHERE rule_id = :ruleId AND source_id = :sourceId AND deleted = 0 AND global_status <> 'Cancel'
             ORDER BY date_created DESC, id DESC
             LIMIT 1",
            ['ruleId' => $ruleId, 'sourceId' => $sourceId]
        );
    }
}
