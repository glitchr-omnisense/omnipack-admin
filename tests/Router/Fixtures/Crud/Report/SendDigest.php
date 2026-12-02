<?php

namespace Tests\Base\Admin\Router\Fixtures\Crud\Report;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Controller\AbstractCrudAction;
use Symfony\Component\HttpFoundation\Response;
use Tests\Base\Admin\Router\Fixtures\Crud\ReportCrudController;

/** No path, no name: both made of the class's name ("sendDigest", "/send-digest"). */
#[CrudAction(methods: ['GET'], crud: ReportCrudController::class)]
final class SendDigest extends AbstractCrudAction
{
    public function __invoke(): Response
    {
        return new Response();
    }
}
