<?php

declare(strict_types=1);

namespace PHPVerify\Bridge\Symfony;

use PHPVerify\Bridge\Console\GenerateTestsCommand;
use PHPVerify\Bridge\Console\VerifyCommand;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Adds the `phpverify:verify` and `phpverify:generate-tests` console commands; enable it only in the `dev` and `test` environments.
 */
final class PHPVerifyBundle extends AbstractBundle
{
    /**
     * Registers the commands for the project directory.
     *
     * @param array<string, mixed> $config Bundle configuration, of which there is none.
     * @param ContainerConfigurator $container Container being configured.
     * @param ContainerBuilder $builder Container builder.
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        foreach ([VerifyCommand::class, GenerateTestsCommand::class] as $command) {
            $container->services()
                ->set($command)
                ->args(['%kernel.project_dir%'])
                ->tag('console.command');
        }
    }
}
