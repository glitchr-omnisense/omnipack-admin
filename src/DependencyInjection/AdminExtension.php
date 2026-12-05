<?php

namespace Base\Admin\DependencyInjection;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\Config\Definition\Processor;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;

use Base\Bundle\AbstractBaseExtension;

class AdminExtension extends AbstractBaseExtension implements PrependExtensionInterface
{
    /**
     * The back office maps no entity: DoctrineBundle's auto_mapping is told so
     * (`mapping: false`), on every entity manager a configuration names.
     *
     * Auto-mapped, the bundle is probed for mapping files: under its root
     * (getPath()), then, finding none there, under its class's own folder -
     * `src/config/doctrine`. This package has a `src/Config` folder (the
     * Base\Admin\Config classes): on a case-insensitive file system shared
     * into a Linux VM (macOS volumes in Docker Desktop), a lookup under the
     * lowercase spelling leaves `src/Config` unopenable for the rest of the
     * process, and the container's class discovery failed on it.
     */
    public function prepend(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('doctrine')) {
            return;
        }

        $mappings = ['mappings' => ['AdminBundle' => ['mapping' => false]]];
        $managers = [];
        foreach ($container->getExtensionConfig('doctrine') as $config) {
            foreach (\is_array($config['orm']['entity_managers'] ?? null) ? $config['orm']['entity_managers'] : [] as $name => $_) {
                $managers[$name] = $mappings;
            }
        }

        $container->prependExtensionConfig('doctrine', ['orm' => [] === $managers ? $mappings : ['entity_managers' => $managers]]);
    }

    public function getConfiguration(array $config, ContainerBuilder $container): AdminConfiguration
    {
        return new AdminConfiguration();
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        //
        // Load service declaration (includes services, controllers,..)
        $loader = new PhpFileLoader($container, new FileLocator(\dirname(__DIR__, 2) . '/config'));
        $loader->load('services.php');

        // Configuration file: ./config/package/admin.yaml
        $processor = new Processor();
        $configuration = new AdminConfiguration();
        $config = $processor->processConfiguration($configuration, $configs);

        // Injected straight into the service rather than left to
        // setConfiguration() below: that helper recurses into EVERY array
        // it meets, so a LIST like ['slug','uuid'] would be flattened into
        // admin.url_identifier.fields.0 / .1 parameters instead of one
        // array parameter - and the entities map, whose keys are FQCNs,
        // would fare worse still. Pulled out of $config so it never
        // reaches that recursion.
        $urlIdentifier = $config['url_identifier'] ?? [];
        unset($config['url_identifier']);

        $resolver = $container->getDefinition(\Base\Field\FieldValueResolver::class)
            ->setArgument('$identifierFields', $urlIdentifier['fields'] ?? \Base\Field\FieldValueResolver::DEFAULT_IDENTIFIER_FIELDS)
            ->setArgument('$identifierFieldsByEntity', $urlIdentifier['entities'] ?? [])
            ->setArgument('$lowercaseIdentifiers', $urlIdentifier['lowercase'] ?? false);

        $this->setConfiguration($container, $config, $configuration->getTreeBuilder()->buildTree()->getName());

        // NB: no setConfigurationAliases() here - Base\Admin IS the canonical
        // namespace of this package; the swapped-segment service aliases the
        // other extension bundles use would only duplicate every definition.
    }
}
