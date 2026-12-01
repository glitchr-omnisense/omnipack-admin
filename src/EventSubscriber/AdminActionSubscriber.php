<?php

namespace Base\Admin\EventSubscriber;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Controller\AbstractCrudAction;
use Base\Admin\Controller\AbstractCrudController;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Runs a CRUD's gate in front of each of its own actions, the way
 * index()/edit()/... run it at their top - but before the action, so it
 * cannot be forgotten: entity permission, the action's own permission,
 * disabled action, CSRF token (see AbstractCrudController::guardAdminAction()).
 *
 * A class action (#[CrudAction(crud: ...)] on a class) is routed with _crud
 * and _crud_action (AdminRouteLoader): its CRUD, from the locator of every
 * CRUD controller (AdminRoutePass), runs the gate and is handed to the
 * action (AbstractCrudAction::setCrud()), whose helpers delegate to it. A
 * method action (#[CrudAction] / #[AdminAction] on a CRUD's method) is
 * gated by its own controller.
 */
class AdminActionSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly ?ContainerInterface $crudControllers = null)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => 'onKernelController'];
    }

    public function onKernelController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $crudFqcn = $request->attributes->get('_crud');
        $name = $request->attributes->get('_crud_action');
        if (\is_string($crudFqcn) && \is_string($name)) {
            $this->guardClassAction($event, $crudFqcn, $name);

            return;
        }

        $controller = $event->getController();
        if (!\is_array($controller) || !$controller[0] instanceof AbstractCrudController || !\is_string($controller[1] ?? null)) {
            return;
        }

        $crudAction = CrudAction::of($controller[0]::class, $controller[1]);
        if (null === $crudAction) {
            return;
        }

        $controller[0]->guardAdminAction($controller[1], $crudAction, $request);
    }

    private function guardClassAction(ControllerEvent $event, string $crudFqcn, string $name): void
    {
        $controller = $event->getController();
        $action = \is_array($controller) ? $controller[0] : $controller;
        $crudAction = \is_object($action) ? CrudAction::ofClass($action::class) : null;
        $crud = null !== $this->crudControllers && $this->crudControllers->has($crudFqcn) ? $this->crudControllers->get($crudFqcn) : null;

        // Never run unguarded: a route of a class action whose CRUD or attribute cannot be found is refused.
        if (null === $crudAction || !$crud instanceof AbstractCrudController) {
            throw new \LogicException(sprintf('The action "%s" of "%s" cannot be guarded: its class carries no #[CrudAction] or its CRUD is no registered AbstractCrudController.', $name, $crudFqcn));
        }

        if ($action instanceof AbstractCrudAction) {
            $action->setCrud($crud, $name);
        }

        $crud->guardAdminAction($name, $crudAction, $event->getRequest());
    }
}
