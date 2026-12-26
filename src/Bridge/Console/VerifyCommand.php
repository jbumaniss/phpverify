<?php

declare(strict_types=1);

namespace PHPVerify\Bridge\Console;

use PHPVerify\Runner\Data\RunRequestData;
use PHPVerify\Runner\VerificationRunner;
use PHPVerify\VerificationStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs the shared runner from the console of a Laravel or Symfony application.
 */
#[AsCommand(name: 'phpverify:verify', description: 'Verify PHP functions and methods against their contracts')]
final class VerifyCommand extends Command
{
    /**
     * @param string $projectDirectory Absolute directory of the application, which paths and `phpverify.json` are relative to.
     * @param VerificationRunner $runner Shared runner.
     */
    public function __construct(private readonly string $projectDirectory, private readonly VerificationRunner $runner = new VerificationRunner())
    {
        parent::__construct();
    }

    /** @inheritDoc */
    protected function configure(): void
    {
        $this
            ->addArgument('paths', InputArgument::IS_ARRAY, 'Files and directories to verify instead of the configured ones')
            ->addOption('config', null, InputOption::VALUE_REQUIRED, 'Configuration file; phpverify.json is used when it exists')
            ->addOption('exclude', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Path or pattern to leave out')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Report format: text or json', 'text');
    }

    /**
     * Runs the command, reporting invalid arguments as unknown: the exit code 1 the console uses means disproved here.
     *
     * @param InputInterface $input Console input.
     * @param OutputInterface $output Console output.
     * @return int Exit code of the run.
     */
    public function run(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::run($input, $output);
        } catch (ExceptionInterface $exception) {
            (new ConsoleReportOutput($output))->writeError("{$exception->getMessage()}\n");

            return VerificationStatus::Unknown->exitCode();
        }
    }

    /** @inheritDoc */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runner->run(
            new RunRequestData(
                $this->projectDirectory,
                $input->getArgument('paths'),
                $input->getOption('exclude'),
                $input->getOption('config'),
                $input->getOption('format'),
            ),
            new ConsoleReportOutput($output),
        );
    }
}
