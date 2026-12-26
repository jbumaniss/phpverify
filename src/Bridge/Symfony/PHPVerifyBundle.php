<?php

declare(strict_types=1);

namespace PHPVerify\Bridge\Symfony;

use PHPVerify\Bridge\Console\VerifyCommand;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Adds the `phpverify:verify` console command; enable it only in the `dev` and `test` environments.
 */
final class PHPVerifyBundle extends AbstractBundle
{
    /**
     * Registers the command for the project directory.
     *
     * @param array<string, mixed> $config Bundle configuration, of which there is none.
     * @param ContainerConfigurator $container Container being configured.
     * @param ContainerBuilder $builder Container builder.
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->services()
            ->set(VerifyCommand::class)
            ->args(['%kernel.project_dir%'])
            ->tag('console.command');
    }
}
