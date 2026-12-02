<?php

namespace Tests\Base\Admin\Router\Fixtures\Crud\Report;

use Base\Admin\Attribute\CrudAction;
use Symfony\Component\HttpFoundation\Response;
use Tests\Base\Admin\Router\Fixtures\Crud\ReportCrudController;

/** A name of its own, and no base class: any invokable is routed (and gated). */
#[CrudAction('/rebuild-all', crud: ReportCrudController::class, name: 'rebuildEverything')]
final class Rebuild
{
    public function __invoke(): Response
    {
        return new Response();
    }
}
