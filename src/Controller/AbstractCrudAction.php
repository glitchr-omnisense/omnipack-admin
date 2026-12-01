<?php

namespace Base\Admin\Controller;

use Base\Admin\Config\Action;
use Base\Admin\Context\AdminContext;
use Base\Contract\UnitOfWork;
use Base\Database\Repository\Repositories;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;

/**
 * A CRUD's action as a page of its own: one class beside the CRUD, with
 * #[CrudAction(path, crud: XCrudController::class)] and __invoke() taking
 * the route's arguments ($entityId, Request...), its services in its
 * constructor - the CRUD keeps only the button (configureActions()).
 *
 *     #[CrudAction('/{entityId}/done', crud: DeadlineCrudController::class)]
 *     final class MarkDone extends AbstractCrudAction
 *     {
 *         public function __invoke(string $entityId): Response
 *         {
 *             $deadline = $this->findEntity($entityId);
 *             $deadline->markDone();
 *             $this->unitOfWork()->flush();
 *
 *             return $this->redirectToIndex();
 *         }
 *     }
 *
 * Before __invoke() runs, AdminActionSubscriber has run the CRUD's gate
 * (permissions, disabled action, CSRF token) and handed the CRUD over: the
 * helpers below are the CRUD's own - findEntity() as the CRUD finds its
 * records, renderCrud() with its menus and customization, the URLs of its
 * pages - whichever CRUD is routed (an application's one replacing the
 * bundle's included).
 */
abstract class AbstractCrudAction extends AbstractController
{
    private ?AbstractCrudController $crud = null;
    private ?string $crudActionName = null;

    /**
     * @internal set by AdminActionSubscriber, once the CRUD's gate has let the request through
     */
    public function setCrud(AbstractCrudController $crud, ?string $name = null): void
    {
        $this->crud = $crud;
        $this->crudActionName = $name;
    }

    /** The CRUD this action belongs to, as routed. */
    protected function getCrud(): AbstractCrudController
    {
        return $this->crud ?? throw new \LogicException(sprintf('"%s" ran outside of its CRUD\'s gate: it is routed by AdminRouteLoader and guarded by AdminActionSubscriber.', static::class));
    }

    /** The action's name ("markDone"): linkToCrudAction()'s, the permission's, the token's (CrudAction::tokenId()). */
    protected function getCrudActionName(): ?string
    {
        return $this->crudActionName;
    }

    /** A record of the CRUD by the identifier the admin links with (id, slug, uuid); a 404 when none. */
    protected function findEntity(string $entityId): object
    {
        return $this->getCrud()->crudActionFindEntity($entityId);
    }

    /** Back to the CRUD's list - the usual end of an action, after its flash. */
    protected function redirectToIndex(): Response
    {
        return $this->redirect($this->crudUrl(Action::INDEX));
    }

    /** Back to a record's page: its identifier or the record itself. */
    protected function redirectToDetail(string|int|object $entity): Response
    {
        return $this->redirect($this->crudUrl(Action::DETAIL, $entity));
    }

    /**
     * A page in the CRUD's frame (its menus, its customizable title), as the
     * CRUD renders its own.
     *
     * @param array<string, mixed> $parameters
     */
    protected function renderCrud(string $template, array $parameters = []): Response
    {
        return $this->getCrud()->crudActionRender($template, $parameters);
    }

    /**
     * The URL of one of the CRUD's pages or actions ("index", "detail",
     * "markDone"...), on a record (its identifier or the record itself) or not.
     *
     * @param array<string, mixed> $parameters
     */
    protected function crudUrl(string $action = Action::INDEX, string|int|object|null $entity = null, array $parameters = []): string
    {
        return $this->getCrud()->crudActionUrl($action, $entity, $parameters);
    }

    /** The persistence the site chose, the CRUD's: flush() after a change. */
    protected function unitOfWork(): UnitOfWork
    {
        return $this->getCrud()->crudActionUnitOfWork();
    }

    protected function repositories(): Repositories
    {
        return $this->getCrud()->crudActionRepositories();
    }

    /** The back office's context, filled by the gate (the CRUD, its config). */
    protected function adminContext(): AdminContext
    {
        return $this->getCrud()->crudActionContext();
    }
}
