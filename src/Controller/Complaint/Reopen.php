<?php

namespace Base\Admin\Controller\Complaint;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Controller\AbstractCrudAction;
use Base\Admin\Controller\Crud\ComplaintCrudController;
use Base\Entity\User\Complaint;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[CrudAction('/{entityId}/reopen', crud: ComplaintCrudController::class)]
final class Reopen extends AbstractCrudAction
{
    use SettlesComplaint;

    public function __invoke(Request $request, string $entityId): Response
    {
        return $this->settle($request, $entityId, Complaint::OPEN, '@admin.complaint.flash.reopened');
    }
}
