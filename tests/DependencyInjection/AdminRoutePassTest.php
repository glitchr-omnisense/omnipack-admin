<?php

namespace Tests\Base\Admin\DependencyInjection;

use Base\Admin\DependencyInjection\Compiler\AdminRoutePass;
use Base\Admin\Router\AdminRouteRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Tests\Base\Admin\Router\Fixtures\Crud\Clash;
use Tests\Base\Admin\Router\Fixtures\Crud\Report;
use Tests\Base\Admin\Router\Fixtures\Crud\ReportCrudController;

require_once __DIR__ . '/../Router/Fixtures/Crud/ReportCrudController.php';
foreach (['Report/Archive', 'Report/SendDigest', 'Clash/Toggle', 'Clash/Refresh'] as $fixture) {
    require_once __DIR__ . '/../Router/Fixtures/Crud/' . $fixture . '.php';
}

/**
 * The classes carrying #[CrudAction] (tagged base.admin.crud_action by
 * AdminBundle's autoconfiguration) handed to the registry - and the ones
 * that cannot be an action refused when the container compiles.
 */
class AdminRoutePassTest extends TestCase
{
    private function process(string ...$actions): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(AdminRouteRegistry::class, AdminRouteRegistry::class)->setArguments(['$controllerFqcns' => [], '$dashboardControllerFqcns' => [], '$urlPrefix' => '/admin', '$crudActionFqcns' => []]);
        $container->register(ReportCrudController::class, ReportCrudController::class)->addTag('base.admin.crud_controller');
        foreach ($actions as $action) {
            $container->register($action, $action)->addTag('base.admin.crud_action');
        }
        (new AdminRoutePass())->process($container);

        return $container;
    }

    public function testTheClassActionsReachTheRegistry(): void
    {
        $container = $this->process(Report\Archive::class, Report\SendDigest::class);

        $this->assertSame([Report\Archive::class, Report\SendDigest::class], $container->getDefinition(AdminRouteRegistry::class)->getArgument('$crudActionFqcns'));
    }

    public function testABuiltInNameIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->process(Clash\Toggle::class);
    }

    public function testAMethodActionsNameIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->process(Clash\Refresh::class);
    }
}
