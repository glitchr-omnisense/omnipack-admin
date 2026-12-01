<?php

namespace Tests\Base\Admin\Controller;

use Base\Admin\Config\Actions;
use Base\Admin\Controller\Complaint\Handle;
use Base\Admin\Controller\Crud\ComplaintCrudController;
use Base\Admin\Router\AdminRouteRegistry;
use Base\Contract\UnitOfWork;
use Base\Database\Repository\Repositories;
use Base\Entity\User\Complaint;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Tests\Base\Admin\FirewallSessionTrait;
use Tests\Base\Admin\ReleasesWhatItHolds;

/**
 * A CRUD's action written as a class of its own (#[CrudAction]): the
 * reports' « Traité » (Base\Admin\Controller\Complaint\Handle), through the
 * host application's kernel - registered and routed as the method was, its
 * button a form posting the token the gate checks, the gate refusing who
 * may not, a wrong token and a disabled action.
 */
class CrudActionGateTest extends KernelTestCase
{
    use ReleasesWhatItHolds;
    use FirewallSessionTrait;

    private UnitOfWork $unitOfWork;
    private Repositories $repositories;
    private SessionInterface $session;
    private ?Complaint $complaint = null;
    /** @var object[] */
    private array $users = [];

    protected function setUp(): void
    {
        if (!class_exists('App\\Kernel') || !class_exists('App\\Entity\\User')) {
            self::markTestSkipped('Requires a host application (the omnibase harness).');
        }

        self::bootKernel();
        $_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] ??= 'phpunit';
        $this->unitOfWork = static::getContainer()->get(UnitOfWork::class);
        $this->repositories = static::getContainer()->get(Repositories::class);

        $this->complaint = new Complaint(null, 'A word out of place.', 'test');
        $this->complaint->setComplainantName('A visitor');
        $this->unitOfWork->persist($this->complaint);
        $this->unitOfWork->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->unitOfWork)) {
            $this->unitOfWork->clear();
            $records = $this->users;
            if ($this->complaint) {
                $records[] = $this->complaint;
            }
            foreach ($records as $record) {
                if ($managed = $this->repositories->of($record::class)->find($record->getId())) {
                    $this->unitOfWork->remove($managed);
                }
            }
            $this->unitOfWork->flush();
        }
        parent::tearDown();
        $this->releaseWhatItHolds();
    }

    /** @param string[] $roles */
    private function signIn(array $roles): void
    {
        $user = new \App\Entity\User();
        $name = 'gate'.bin2hex(random_bytes(4));
        if (method_exists($user, 'setUsername')) {
            $user->setUsername($name);
        }
        $user->setEmail($name.'@example.org');
        $user->setPlainPassword('test-'.$name);
        $user->setRoles($roles);
        $this->unitOfWork->persist($user);
        $this->unitOfWork->flush();
        $this->users[] = $user;

        $this->session = static::getContainer()->get('session.factory')->createSession();
        self::signInto($this->session, $user, '/admin/complaints');
    }

    /** @param array<string, mixed> $parameters */
    private function request(string $method, string $path, array $parameters = []): Response
    {
        $request = Request::create($path, $method, $parameters);
        $request->cookies->set($this->session->getName(), $this->session->getId());

        return static::$kernel->handle($request);
    }

    private function handlePath(): string
    {
        return '/admin/complaints/'.$this->complaint->getId().'/handle';
    }

    /** The token of the form posting to $action, read from the page as a browser has it. */
    private function token(string $html, string $action): string
    {
        $pattern = '#action="'.preg_quote($action, '#').'"[^>]*>\s*<input type="hidden" name="_token" value="([^"]+)"#';
        $this->assertMatchesRegularExpression($pattern, $html, 'the action renders as a form posting its token');
        preg_match($pattern, $html, $match);

        return html_entity_decode($match[1]);
    }

    private function status(): string
    {
        $this->unitOfWork->clear();

        return $this->repositories->of(Complaint::class)->find($this->complaint->getId())->getStatus();
    }

    public function testTheActionIsRegisteredAndRoutedAsTheMethodWas(): void
    {
        $registry = static::getContainer()->get(AdminRouteRegistry::class);
        $this->assertArrayHasKey('handle', $registry->getCrudActions(ComplaintCrudController::class));

        $route = static::getContainer()->get('router')->getRouteCollection()->get('admin_crud_complaints_handle');
        $this->assertNotNull($route);
        $this->assertSame('/admin/complaints/{entityId}/handle', $route->getPath());
        $this->assertSame(['POST'], $route->getMethods());
        $this->assertSame(Handle::class, $route->getDefault('_controller'));
    }

    public function testItRunsWithTheTokenItsFormPosts(): void
    {
        $this->signIn(['ROLE_SUPERADMIN']);
        $page = $this->request('GET', '/admin/complaints/'.$this->complaint->getId());
        $this->assertSame(200, $page->getStatusCode());

        $response = $this->request('POST', $this->handlePath(), ['_token' => $this->token((string) $page->getContent(), $this->handlePath())]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringEndsWith('/admin/complaints', (string) $response->headers->get('Location'));
        $this->assertSame(Complaint::HANDLED, $this->status());
    }

    public function testAWrongTokenIsRefused(): void
    {
        $this->signIn(['ROLE_SUPERADMIN']);

        $this->assertSame(403, $this->request('POST', $this->handlePath(), ['_token' => 'forged'])->getStatusCode());
        $this->assertSame(Complaint::OPEN, $this->status());
    }

    public function testWhoMayNotIsRefused(): void
    {
        $this->signIn(['ROLE_USER']);

        $this->assertSame(403, $this->request('POST', $this->handlePath(), ['_token' => 'any'])->getStatusCode());
        $this->assertSame(Complaint::OPEN, $this->status());
    }

    public function testADisabledActionAnswersNotFound(): void
    {
        $this->signIn(['ROLE_SUPERADMIN']);
        // the CRUD's actions as configureActions() would give them with ->disable('handle')
        $crud = static::getContainer()->get(ComplaintCrudController::class);
        $actions = (new \ReflectionMethod($crud, 'getActionsConfig'))->invoke($crud);
        $this->assertInstanceOf(Actions::class, $actions);
        $actions->disable('handle');

        $this->assertSame(404, $this->request('POST', $this->handlePath(), ['_token' => 'any'])->getStatusCode());
        $this->assertSame(Complaint::OPEN, $this->status());
    }
}
