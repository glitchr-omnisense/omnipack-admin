<?php

namespace Tests\Base\Admin\DependencyInjection;

use Base\Admin\DependencyInjection\AdminExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

/**
 * DoctrineBundle's auto_mapping told the bundle maps nothing, so that it
 * never probes the bundle's class folder for `config/doctrine` (a lowercase
 * lookup that breaks `src/Config` on macOS volumes shared into Docker).
 */
class AdminExtensionPrependTest extends TestCase
{
    private function container(array ...$doctrine): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new class extends Extension {
            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return 'doctrine';
            }
        });
        foreach ($doctrine as $config) {
            $container->loadFromExtension('doctrine', $config);
        }

        return $container;
    }

    public function testTheDefaultEntityManagerMapsNothingOfTheBundle(): void
    {
        $container = $this->container(['orm' => ['auto_mapping' => true]]);
        (new AdminExtension())->prepend($container);

        $this->assertSame(['orm' => ['mappings' => ['AdminBundle' => ['mapping' => false]]]], $container->getExtensionConfig('doctrine')[0]);
    }

    public function testEveryEntityManagerNamedMapsNothingOfTheBundle(): void
    {
        $container = $this->container(['orm' => ['entity_managers' => ['main' => ['auto_mapping' => true], 'archive' => []]]]);
        (new AdminExtension())->prepend($container);

        $none = ['mappings' => ['AdminBundle' => ['mapping' => false]]];
        $this->assertSame(['orm' => ['entity_managers' => ['main' => $none, 'archive' => $none]]], $container->getExtensionConfig('doctrine')[0]);
    }

    public function testNothingWithoutDoctrine(): void
    {
        $container = new ContainerBuilder();
        (new AdminExtension())->prepend($container);

        $this->assertFalse($container->hasExtension('doctrine'));
        $this->assertSame([], $container->getExtensionConfig('doctrine'));
    }
}
