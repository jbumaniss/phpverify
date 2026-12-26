<?php

declare(strict_types=1);

namespace PHPVerify\Bridge\Console;

use PHPVerify\Runner\VerificationRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs the shared runner from the console of a Laravel or Symfony application.
 */
#[AsCommand(name: 'phpverify:verify', description: 'Verify PHP functions and methods against their contracts')]
final class VerifyCommand extends AbstractRunnerCommand
{
    /**
     * @param string $projectDirectory Absolute directory of the application, which paths and `phpverify.json` are relative to.
     * @param VerificationRunner $runner Shared runner.
     */
    public function __construct(string $projectDirectory, private readonly VerificationRunner $runner = new VerificationRunner())
    {
        parent::__construct($projectDirectory);
    }

    /** @inheritDoc */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runner->run($this->request($input), new ConsoleReportOutput($output));
    }
}
