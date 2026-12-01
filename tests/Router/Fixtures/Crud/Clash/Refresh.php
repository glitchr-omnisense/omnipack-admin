<?php

namespace Tests\Base\Admin\Router\Fixtures\Crud\Clash;

use Base\Admin\Attribute\CrudAction;
use Symfony\Component\HttpFoundation\Response;
use Tests\Base\Admin\Router\Fixtures\Crud\ReportCrudController;

/** Named after a method action of the same CRUD (ReportCrudController::refresh()): refused. */
#[CrudAction('/refresh-again', crud: ReportCrudController::class)]
final class Refresh
{
    public function __invoke(): Response
    {
        return new Response();
    }
}
