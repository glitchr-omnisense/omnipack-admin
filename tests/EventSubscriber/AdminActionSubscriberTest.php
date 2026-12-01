<?php

namespace Tests\Base\Admin\EventSubscriber;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\EventSubscriber\AdminActionSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Tests\Base\Admin\Router\Fixtures\Crud\Report\Archive;
use Tests\Base\Admin\Router\Fixtures\Crud\Report\Rebuild;
use Tests\Base\Admin\Router\Fixtures\Crud\ReportCrudController;

require_once __DIR__ . '/../Router/Fixtures/Crud/ReportCrudController.php';
require_once __DIR__ . '/../Router/Fixtures/Crud/Report/Archive.php';
require_once __DIR__ . '/../Router/Fixtures/Crud/Report/Rebuild.php';

/**
 * The gate in front of a CRUD's actions: a class action's is its CRUD's,
 * found by the route's _crud, run with the action's name and attribute, the
 * CRUD handed to the action; a method action's is its controller's, as in 2.2.
 * What the gate itself refuses (permission, disabled, token) is
 * AbstractCrudController::guardAdminAction()'s - CrudActionGateTest.
 */
class AdminActionSubscriberTest extends TestCase
{
    /** A CRUD that records the gates it runs. */
    private function crud(): ReportCrudController
    {
        return new class extends ReportCrudController {
            /** @var list<array{string, CrudAction}> */
            public array $guarded = [];

            public function guardAdminAction(string $name, CrudAction $crudAction, Request $request): void
            {
                $this->guarded[] = [$name, $crudAction];
            }
        };
    }

    private function event(callable $controller, array $attributes = []): ControllerEvent
    {
        $request = Request::create('/admin/reports/1/archive', 'POST');
        $request->attributes->add($attributes);

        return new ControllerEvent($this->createMock(HttpKernelInterface::class), $controller, $request, HttpKernelInterface::MAIN_REQUEST);
    }

    public function testAClassActionIsGatedByItsCrudAndGivenIt(): void
    {
        $crud = $this->crud();
        $action = new Archive();
        $subscriber = new AdminActionSubscriber(new ServiceLocator([ReportCrudController::class => static fn () => $crud]));

        $subscriber->onKernelController($this->event($action, ['_crud' => ReportCrudController::class, '_crud_action' => 'archive']));

        $this->assertCount(1, $crud->guarded);
        $this->assertSame('archive', $crud->guarded[0][0]);
        $this->assertSame('/{entityId}/archive', $crud->guarded[0][1]->path);
        $this->assertSame($crud, (new \ReflectionMethod($action, 'getCrud'))->invoke($action), 'the action\'s helpers are its CRUD\'s');
    }

    public function testAnInvokableWithoutTheBaseClassIsGatedToo(): void
    {
        $crud = $this->crud();
        $subscriber = new AdminActionSubscriber(new ServiceLocator([ReportCrudController::class => static fn () => $crud]));

        $subscriber->onKernelController($this->event(new Rebuild(), ['_crud' => ReportCrudController::class, '_crud_action' => 'rebuildEverything']));

        $this->assertSame('rebuildEverything', $crud->guarded[0][0]);
    }

    public function testAClassActionWhoseCrudIsUnknownNeverRuns(): void
    {
        $subscriber = new AdminActionSubscriber(new ServiceLocator([]));

        $this->expectException(\LogicException::class);
        $subscriber->onKernelController($this->event(new Archive(), ['_crud' => ReportCrudController::class, '_crud_action' => 'archive']));
    }

    public function testAMethodActionIsGatedByItsController(): void
    {
        $crud = $this->crud();
        $subscriber = new AdminActionSubscriber(new ServiceLocator([]));

        $subscriber->onKernelController($this->event([$crud, 'refresh']));
        $subscriber->onKernelController($this->event([$crud, 'notAnAction']));

        $this->assertSame(['refresh'], array_column($crud->guarded, 0), 'the method action alone');
    }
}
