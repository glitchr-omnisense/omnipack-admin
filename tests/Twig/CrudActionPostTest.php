<?php

namespace Tests\Base\Admin\Twig;

use Base\Admin\Config\Action;
use Base\Admin\Router\AdminRouteRegistry;
use Base\Admin\Router\AdminUrlGenerator;
use Base\Admin\Twig\AdminTwigExtension;
use Base\Field\FieldValueResolver;
use PHPUnit\Framework\TestCase;
use Tests\Base\Admin\Router\Fixtures\Crud\Report;
use Tests\Base\Admin\Router\Fixtures\Crud\ReportCrudController;

require_once __DIR__ . '/../Router/Fixtures/Crud/ReportCrudController.php';
require_once __DIR__ . '/../Router/Fixtures/Crud/Report/Archive.php';
require_once __DIR__ . '/../Router/Fixtures/Crud/Report/SendDigest.php';

/**
 * admin_action_post(): an action whose route takes no GET is a form - its
 * token, a submit button - whether the action is a method of the CRUD or a
 * class of its own, which only the registry knows.
 */
class CrudActionPostTest extends TestCase
{
    private function extension(?AdminRouteRegistry $registry): AdminTwigExtension
    {
        return new AdminTwigExtension($this->createMock(AdminUrlGenerator::class), $this->createMock(FieldValueResolver::class), $registry);
    }

    private function post(?AdminRouteRegistry $registry, string $name): bool
    {
        return $this->extension($registry)->adminActionPost(Action::new($name)->linkToCrudAction($name), ReportCrudController::class);
    }

    public function testAClassActionThatTakesNoGetIsAForm(): void
    {
        $registry = new AdminRouteRegistry([ReportCrudController::class], [], '/admin', [Report\Archive::class, Report\SendDigest::class]);

        $this->assertTrue($this->post($registry, 'archive'));
        $this->assertFalse($this->post($registry, 'sendDigest'), 'a GET one is a link');
        $this->assertFalse($this->post($registry, 'detail'), 'a built-in one too');
    }

    public function testAMethodActionStillIs(): void
    {
        $this->assertTrue($this->post(new AdminRouteRegistry([ReportCrudController::class]), 'refresh'));
        $this->assertTrue($this->post(null, 'refresh'), 'without the registry as well');
        $this->assertFalse($this->post(null, 'exportAll'));
    }

    public function testTheTokenIdKeepsItsName(): void
    {
        $functions = [];
        foreach ($this->extension(null)->getFunctions() as $function) {
            $functions[$function->getName()] = $function->getCallable();
        }

        $this->assertSame('admin-action-archive', $functions['crud_action_token_id']('archive'));
        $this->assertSame('admin-action-archive', $functions['admin_action_token_id']('archive'));
    }
}
