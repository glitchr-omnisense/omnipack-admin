<?php

namespace Tests\Base\Admin\Router;

use Base\Admin\Controller\DashboardController;
use Base\Admin\Router\AdminRouteLoader;
use Base\Admin\Router\AdminRouteRegistry;
use PHPUnit\Framework\TestCase;
use Base\Admin\Attribute\CrudAction;
use Tests\Base\Admin\Router\Fixtures\Crud\ChildReportCrudController;
use Tests\Base\Admin\Router\Fixtures\Crud\Clash;
use Tests\Base\Admin\Router\Fixtures\Crud\ClashingCrudController;
use Tests\Base\Admin\Router\Fixtures\Crud\Report;
use Tests\Base\Admin\Router\Fixtures\Crud\ReportCrudController;
use Tests\Base\Admin\Router\Fixtures\RoutedDashboardControllerFixture;

// run under the host app's PHPUnit too, whose autoloader knows no Tests\Base\Admin\
require_once __DIR__ . '/Fixtures/Crud/ReportCrudController.php';
require_once __DIR__ . '/Fixtures/Crud/ClashingCrudController.php';
require_once __DIR__ . '/Fixtures/Crud/ChildReportCrudController.php';
foreach (['Report/Archive', 'Report/SendDigest', 'Report/Rebuild', 'Clash/Toggle', 'Clash/Refresh'] as $fixture) {
    require_once __DIR__ . '/Fixtures/Crud/' . $fixture . '.php';
}

class AdminRouteLoaderTest extends TestCase
{
    public function testSynthesizesTheAdminRouteForTheZeroConfigDefault(): void
    {
        $registry = new AdminRouteRegistry([], [DashboardController::class]);
        $loader = new AdminRouteLoader($registry);

        $routes = $loader->load('.', AdminRouteLoader::TYPE);
        $route = $routes->get('admin');

        $this->assertNotNull($route, 'A default dashboard with no #[Route] of its own must get one synthesized.');
        $this->assertSame('/admin', $route->getPath());
        $this->assertSame(DashboardController::class . '::index', $route->getDefault('_controller'));
    }

    public function testDoesNotDuplicateAnAlreadyRoutedDashboardController(): void
    {
        $registry = new AdminRouteRegistry([], [RoutedDashboardControllerFixture::class]);
        $loader = new AdminRouteLoader($registry);

        $routes = $loader->load('.', AdminRouteLoader::TYPE);

        $this->assertNull(
            $routes->get('admin'),
            'A dashboard controller that already declares its own #[Route] must not get a duplicate synthesized on top of it.'
        );
    }

    public function testNoDashboardControllerRegisteredSynthesizesNothing(): void
    {
        $registry = new AdminRouteRegistry([]);
        $loader = new AdminRouteLoader($registry);

        $routes = $loader->load('.', AdminRouteLoader::TYPE);

        $this->assertNull($routes->get('admin'));
    }

    public function testRegistersTheAdminActionsOfACrudUnderItsSlug(): void
    {
        $registry = new AdminRouteRegistry([ReportCrudController::class]);
        $routes = (new AdminRouteLoader($registry))->load('.', AdminRouteLoader::TYPE);

        $refresh = $routes->get('admin_crud_reports_refresh');
        $this->assertNotNull($refresh);
        $this->assertSame('/admin/reports/refresh', $refresh->getPath());
        $this->assertSame(['POST'], $refresh->getMethods());
        $this->assertSame(ReportCrudController::class . '::refresh', $refresh->getDefault('_controller'));

        $publish = $routes->get('admin_crud_reports_publish');
        $this->assertSame('/admin/reports/{entityId}/publish', $publish->getPath());
        $this->assertSame('[^/]+', $publish->getRequirement('entityId'));

        // no path: the method's name, kebab-cased
        $this->assertSame('/admin/reports/export-all', $routes->get('admin_crud_reports_exportAll')->getPath());
        $this->assertSame(['GET'], $routes->get('admin_crud_reports_exportAll')->getMethods());

        $this->assertNull($routes->get('admin_crud_reports_notAnAction'));
    }

    public function testMountsAdminActionsBeforeTheRecordCatchAll(): void
    {
        $registry = new AdminRouteRegistry([ReportCrudController::class]);
        $names = array_keys((new AdminRouteLoader($registry))->load('.', AdminRouteLoader::TYPE)->all());

        // "/reports/export-all" is a path of its own, not a record called "export-all"
        $this->assertLessThan(array_search('admin_crud_reports_detail', $names, true), array_search('admin_crud_reports_exportAll', $names, true));
    }

    public function testRefusesToRedeclareABuiltInAction(): void
    {
        $this->expectException(\LogicException::class);

        (new AdminRouteLoader(new AdminRouteRegistry([ClashingCrudController::class])))->load('.', AdminRouteLoader::TYPE);
    }

    /** @return string[] the class actions of the fixtures, as AdminRoutePass collects them */
    private static function classActions(): array
    {
        return [Report\Archive::class, Report\SendDigest::class, Report\Rebuild::class];
    }

    public function testRegistersTheClassActionsOfACrudUnderItsSlug(): void
    {
        $registry = new AdminRouteRegistry([ReportCrudController::class], [], '/admin', self::classActions());
        $routes = (new AdminRouteLoader($registry))->load('.', AdminRouteLoader::TYPE);

        // named and mounted as a method action of the same name would be
        $archive = $routes->get('admin_crud_reports_archive');
        $this->assertNotNull($archive);
        $this->assertSame('/admin/reports/{entityId}/archive', $archive->getPath());
        $this->assertSame(['POST'], $archive->getMethods());
        $this->assertSame('[^/]+', $archive->getRequirement('entityId'));
        // the class is the controller; the gate reads whose and which
        $this->assertSame(Report\Archive::class, $archive->getDefault('_controller'));
        $this->assertSame(ReportCrudController::class, $archive->getDefault('_crud'));
        $this->assertSame('archive', $archive->getDefault('_crud_action'));

        // no path, no name: the class's
        $digest = $routes->get('admin_crud_reports_sendDigest');
        $this->assertSame('/admin/reports/send-digest', $digest->getPath());
        $this->assertSame(['GET'], $digest->getMethods());

        // a name of its own
        $this->assertSame('/admin/reports/rebuild-all', $routes->get('admin_crud_reports_rebuildEverything')->getPath());
        $this->assertNull($routes->get('admin_crud_reports_rebuild'));

        // the method actions are still there
        $this->assertSame(ReportCrudController::class . '::refresh', $routes->get('admin_crud_reports_refresh')->getDefault('_controller'));
    }

    public function testMountsClassActionsBeforeTheRecordCatchAll(): void
    {
        $registry = new AdminRouteRegistry([ReportCrudController::class], [], '/admin', self::classActions());
        $names = array_keys((new AdminRouteLoader($registry))->load('.', AdminRouteLoader::TYPE)->all());

        $this->assertLessThan(array_search('admin_crud_reports_detail', $names, true), array_search('admin_crud_reports_sendDigest', $names, true));
        $this->assertLessThan(array_search('admin_crud_reports_detail', $names, true), array_search('admin_crud_reports_rebuildEverything', $names, true));
    }

    public function testACrudExtendingAnotherKeepsItsClassActions(): void
    {
        $registry = new AdminRouteRegistry([ChildReportCrudController::class], [], '/admin', self::classActions());
        $routes = (new AdminRouteLoader($registry))->load('.', AdminRouteLoader::TYPE);

        $archive = $routes->get('admin_crud_child_reports_archive');
        $this->assertNotNull($archive);
        $this->assertSame(ChildReportCrudController::class, $archive->getDefault('_crud'), 'the CRUD routed runs the gate');
    }

    public function testTheRegistryFindsMethodAndClassActionsByName(): void
    {
        $registry = new AdminRouteRegistry([ReportCrudController::class], [], '/admin', self::classActions());

        $this->assertSame(['archive', 'rebuildEverything', 'sendDigest'], array_keys($registry->getCrudActions(ReportCrudController::class)));
        $this->assertSame('/{entityId}/archive', $registry->getCrudAction(ReportCrudController::class, 'archive')?->path);
        $this->assertTrue($registry->getCrudAction(ReportCrudController::class, 'archive')->isEntityAction());
        // a method action (the deprecated #[AdminAction] is a #[CrudAction])
        $this->assertInstanceOf(CrudAction::class, $registry->getCrudAction(ReportCrudController::class, 'refresh'));
        $this->assertNull($registry->getCrudAction(ReportCrudController::class, 'index'));
        $this->assertNull($registry->getCrudAction(ReportCrudController::class, 'notAnAction'));
        $this->assertSame([], $registry->getCrudActions(ClashingCrudController::class));
    }

    public function testRefusesAClassActionNamedAfterABuiltInAction(): void
    {
        $this->expectException(\LogicException::class);

        (new AdminRouteLoader(new AdminRouteRegistry([ReportCrudController::class], [], '/admin', [Clash\Toggle::class])))->load('.', AdminRouteLoader::TYPE);
    }

    public function testRefusesAClassActionNamedAfterAMethodAction(): void
    {
        $this->expectException(\LogicException::class);

        (new AdminRouteLoader(new AdminRouteRegistry([ReportCrudController::class], [], '/admin', [Clash\Refresh::class])))->load('.', AdminRouteLoader::TYPE);
    }

    public function testTheTokenIdIsTheActionsName(): void
    {
        $this->assertSame('admin-action-archive', CrudAction::tokenId('archive'));
        $this->assertSame('markDone', (new CrudAction(crud: ReportCrudController::class))->nameFor('Base\\Company\\Controller\\Admin\\Deadline\\MarkDone'));
        $this->assertSame('/mark-done', (new CrudAction())->getPath('markDone'));
    }
}
