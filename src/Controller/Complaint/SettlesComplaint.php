<?php

namespace Base\Admin\Controller\Complaint;

use Base\Entity\User\Complaint;
use Base\Security\Voter\ComplaintVoter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A report settled - handled, dismissed or opened again - with the answer
 * posted (or the one it had), by the staff member signed in; then the list.
 */
trait SettlesComplaint
{
    private function settle(Request $request, string $entityId, string $status, string $flash): Response
    {
        /** @var Complaint $complaint */
        $complaint = $this->findEntity($entityId);
        $this->denyAccessUnlessGranted(ComplaintVoter::HANDLE, $complaint);
        $user = $this->getUser();
        $complaint->settle($status, $user instanceof \Base\Entity\User ? $user : null, $request->request->get('answer') ?? $complaint->getAnswer());
        $this->unitOfWork()->flush();
        $this->addFlash('success', $flash);

        return $this->redirectToIndex();
    }
}
