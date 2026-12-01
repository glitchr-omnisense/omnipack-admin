<?php

namespace Base\Admin\Controller;

use Base\Admin\Context\AdminContext;
use Base\Admin\Menu\MenuBuilder;
use Base\Demo\DemoAccountRegistry;
use Base\Demo\DemoMode;
use Base\Demo\DemoSwitches;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * « Démonstration »: which demonstration accounts may sign in (omnisense/omnibase 7.3's Base\Demo\DemoSwitches) -
 * one switch for each, the back office's at once too. The super-administrator's screen, in the `demo` environment
 * alone (AdminRouteLoader routes it there only); the switches are kept outside the database, so the nightly reset
 * leaves them. Every write is a POST with its token.
 */
class DemoController extends AbstractController
{
    public const TOKEN = 'admin-demo';
    /** The super-administrator's fixture, named after its role (as Base\View\Demo looks it up). */
    private const SUPER_ADMIN = 'superadmin';

    public function __construct(
        private readonly DemoSwitches $switches,
        private readonly DemoAccountRegistry $accounts,
        private readonly TranslatorInterface $translator,
        private readonly AdminContext $adminContext,
        private readonly MenuBuilder $menuBuilder,
        private readonly ?DemoMode $mode = null,
    ) {
    }

    /** Switched off (base.demo.enabled): no such screen, as without omnibridge/demo. */
    private function denyUnlessRunning(): void
    {
        if (null !== $this->mode && !$this->mode->isActive()) {
            throw $this->createNotFoundException();
        }
    }

    public function index(): Response
    {
        $this->denyUnlessRunning();
        $this->denyAccessUnlessGranted('ROLE_SUPERADMIN');

        $offered = $this->accounts->offered();
        $rows = [['identifier' => self::SUPER_ADMIN, 'label' => '@demo.sign_in.super_admin', 'public' => false, 'open' => $this->switches->isOpen(self::SUPER_ADMIN)]];
        foreach ($this->accounts->all() as $identifier => $account) {
            $rows[] = ['identifier' => (string) $identifier, 'label' => $account->label, 'public' => isset($offered[$identifier]), 'open' => $this->switches->isOpen((string) $identifier)];
        }
        usort($rows, static fn (array $a, array $b): int => [$a['public'], 0] <=> [$b['public'], 0]);

        if ([] === $this->adminContext->getMainMenu()) {
            $this->adminContext->setMainMenu($this->menuBuilder->buildDefault());
        }
        if ([] === $this->adminContext->getUserMenu()) {
            $this->adminContext->setUserMenu($this->menuBuilder->buildUserMenuDefault($this->getUser()));
        }

        return $this->render('@Admin/page/demo.html.twig', ['admin_context' => $this->adminContext, 'page' => 'demo', 'rows' => $rows]);
    }

    /** One account switched (identifier, open = 1 or 0), or every back-office account at once (scope = back_office). */
    public function switch(Request $request): RedirectResponse
    {
        $this->denyUnlessRunning();
        $this->denyAccessUnlessGranted('ROLE_SUPERADMIN');
        if (!$this->isCsrfTokenValid(self::TOKEN, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid token.');
        }
        $open = '1' === $request->request->getString('open');
        $identifiers = 'back_office' === $request->request->getString('scope')
            ? [self::SUPER_ADMIN, ...array_map('strval', array_keys(array_diff_key($this->accounts->all(), $this->accounts->offered())))]
            : [$request->request->getString('identifier')];
        $known = [self::SUPER_ADMIN, ...array_map('strval', array_keys($this->accounts->all()))];
        foreach ($identifiers as $identifier) {
            if (\in_array($identifier, $known, true)) {
                $this->switches->open($identifier, $open);
            }
        }
        $this->addFlash('success', $this->translator->trans($open ? 'page.demo.opened' : 'page.demo.closed', ['%count%' => \count($identifiers)], 'admin'));

        return $this->redirectToRoute('admin_demo');
    }
}
