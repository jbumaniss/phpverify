<?php

declare(strict_types=1);

namespace PHPVerify\Bridge\Console;

use PHPVerify\Runner\Data\GenerationRequestData;
use PHPVerify\Runner\GenerationRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Generates PHPUnit tests from the console of a Laravel or Symfony application.
 */
#[AsCommand(name: 'phpverify:generate-tests', description: 'Generate PHPUnit tests that sample verified contracts')]
final class GenerateTestsCommand extends AbstractRunnerCommand
{
    /**
     * @param string $projectDirectory Absolute directory of the application, which paths and `phpverify.json` are relative to.
     * @param GenerationRunner $runner Shared runner.
     */
    public function __construct(string $projectDirectory, private readonly GenerationRunner $runner = new GenerationRunner())
    {
        parent::__construct($projectDirectory);
    }

    /** @inheritDoc */
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('check', null, InputOption::VALUE_NONE, 'Report files that are missing or not up to date without writing any')
            ->addOption('overwrite', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Test file to replace although it was edited or not generated');
    }

    /** @inheritDoc */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runner->run(
            new GenerationRequestData($this->request($input), $input->getOption('check'), $input->getOption('overwrite')),
            new ConsoleReportOutput($output),
        );
    }
}
