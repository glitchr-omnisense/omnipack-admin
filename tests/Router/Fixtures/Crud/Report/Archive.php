<?php

namespace Tests\Base\Admin\Router\Fixtures\Crud\Report;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Controller\AbstractCrudAction;
use Symfony\Component\HttpFoundation\Response;
use Tests\Base\Admin\Router\Fixtures\Crud\ReportCrudController;

/** A record's action as a class of its own: POST, its path given. */
#[CrudAction('/{entityId}/archive', crud: ReportCrudController::class)]
final class Archive extends AbstractCrudAction
{
    public function __invoke(string $entityId): Response
    {
        return $this->redirectToIndex();
    }
}
