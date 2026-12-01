<?php

namespace Tests\Base\Admin\Router\Fixtures\Crud\Clash;

use Base\Admin\Attribute\CrudAction;
use Symfony\Component\HttpFoundation\Response;
use Tests\Base\Admin\Router\Fixtures\Crud\ReportCrudController;

/** Named after a built-in action: refused. */
#[CrudAction('/{entityId}/flip', crud: ReportCrudController::class)]
final class Toggle
{
    public function __invoke(string $entityId): Response
    {
        return new Response();
    }
}
