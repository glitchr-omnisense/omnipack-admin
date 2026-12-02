<?php

namespace Base\Admin\DependencyInjection\Compiler;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\EventSubscriber\AdminActionSubscriber;
use Base\Admin\Router\AdminRouteLoader;
use Base\Admin\Router\AdminRouteRegistry;
use Base\Admin\Security\CrudAccessChecker;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Collects every service tagged base.admin.crud_controller into the
 * AdminRouteRegistry constructor argument, so routes and URLs resolve
 * from a compiled list instead of runtime reflection - and into a service
 * locator keyed by class for CrudAccessChecker, which reads a controller's
 * entity permission without routing a request through it, and for
 * AdminActionSubscriber, which runs a CRUD's gate in front of its actions.
 *
 * And every class tagged base.admin.crud_action (#[CrudAction] on a class,
 * see AdminBundle::build()) into the registry too, checked here: a CRUD
 * named, __invoke(), a name that is neither a built-in action's nor a
 * method action's of the same CRUD, nor another class action's.
 */
class AdminRoutePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(AdminRouteRegistry::class)) {
            return;
        }

        $controllers = [];
        $locator = [];
        foreach ($container->findTaggedServiceIds('base.admin.crud_controller') as $serviceId => $tags) {
            $class = $container->getDefinition($serviceId)->getClass() ?? $serviceId;
            if ($container->getDefinition($serviceId)->isAbstract()) {
                continue;
            }
            $controllers[] = $class;
            $locator[$class] ??= new Reference($serviceId);
        }

        $dashboardControllers = [];
        foreach ($container->findTaggedServiceIds('base.admin.dashboard_controller') as $serviceId => $tags) {
            $definition = $container->getDefinition($serviceId);
            if ($definition->isAbstract()) {
                continue;
            }
            $dashboardControllers[] = $definition->getClass() ?? $serviceId;
        }

        $crudActions = [];
        $taken = [];
        foreach ($container->findTaggedServiceIds('base.admin.crud_action') as $serviceId => $tags) {
            $definition = $container->getDefinition($serviceId);
            $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? $serviceId);
            if ($definition->isAbstract() || !\is_string($class) || !class_exists($class)) {
                continue;
            }
            $attribute = CrudAction::ofClass($class);
            if (null === $attribute) {
                continue;
            }
            if (null === $attribute->crud) {
                throw new \LogicException(sprintf('#[CrudAction] on the class "%s" names no CRUD: add crud: XCrudController::class.', $class));
            }
            if (!class_exists($attribute->crud)) {
                throw new \LogicException(sprintf('#[CrudAction] on "%s" names the CRUD "%s", which does not exist.', $class, $attribute->crud));
            }
            if (!method_exists($class, '__invoke')) {
                throw new \LogicException(sprintf('"%s" carries #[CrudAction] and has no __invoke(): the action runs it.', $class));
            }
            $name = $attribute->nameFor($class);
            if (\in_array($name, AdminRouteLoader::BUILT_IN_ACTIONS, true)) {
                throw new \LogicException(sprintf('"%s" is named after the built-in CRUD action "%s": #[CrudAction] only declares new ones.', $class, $name));
            }
            if (null !== CrudAction::of($attribute->crud, $name)) {
                throw new \LogicException(sprintf('"%s" and "%s::%s()" both declare the action "%s".', $class, $attribute->crud, $name, $name));
            }
            $key = $attribute->crud . '::' . $name;
            if (isset($taken[$key])) {
                throw new \LogicException(sprintf('"%s" and "%s" both declare the action "%s" of "%s".', $taken[$key], $class, $name, $attribute->crud));
            }
            $taken[$key] = $class;
            $crudActions[] = $class;
        }

        $container->getDefinition(AdminRouteRegistry::class)->setArgument('$controllerFqcns', array_unique($controllers));
        $container->getDefinition(AdminRouteRegistry::class)->setArgument('$crudActionFqcns', $crudActions);
        $container->getDefinition(AdminRouteRegistry::class)->setArgument('$dashboardControllerFqcns', array_unique($dashboardControllers));

        $controllersLocator = ServiceLocatorTagPass::register($container, $locator);
        if ($container->hasDefinition(CrudAccessChecker::class)) {
            $container->getDefinition(CrudAccessChecker::class)->setArgument('$controllers', $controllersLocator);
        }
        if ($container->hasDefinition(AdminActionSubscriber::class)) {
            $container->getDefinition(AdminActionSubscriber::class)->setArgument('$crudControllers', $controllersLocator);
        }
    }
}
