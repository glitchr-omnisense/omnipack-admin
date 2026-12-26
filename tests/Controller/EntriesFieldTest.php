<?php

namespace Tests\Base\Admin\Controller;

use Base\Contract\UnitOfWork;
use Base\Database\Repository\Repositories;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Tests\Base\Admin\FirewallSessionTrait;
use Tests\Base\Admin\ReleasesWhatItHolds;

/**
 * "Add an item" in the forms of the back office, whole requests through the host's kernel (the omnibase harness): the
 * script of a list reads the new entry on the element around the button (data-prototype, on data-collection-field or
 * data-array-field). The form printed the label and the widget alone, and the button did nothing.
 */
class EntriesFieldTest extends KernelTestCase
{
    use ReleasesWhatItHolds;
    use FirewallSessionTrait;

    private UnitOfWork $unitOfWork;
    private SessionInterface $session;
    private ?object $user = null;

    protected function setUp(): void
    {
        if (!class_exists('App\\Kernel') || !class_exists('App\\Entity\\User')) {
            self::markTestSkipped('Requires a host application (the omnibase harness).');
        }
        self::bootKernel();
        $_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] ??= 'phpunit';
        $this->unitOfWork = static::getContainer()->get(UnitOfWork::class);

        $name = 'entries'.bin2hex(random_bytes(4));
        $user = new \App\Entity\User();
        if (method_exists($user, 'setUsername')) {
            $user->setUsername($name);
        }
        $user->setEmail($name.'@example.org');
        $user->setPlainPassword('test-'.$name);
        $user->setRoles(['ROLE_SUPERADMIN']);
        $this->unitOfWork->persist($user);
        $this->unitOfWork->flush();
        $this->user = $user;

        $this->session = static::getContainer()->get('session.factory')->createSession();
        self::signInto($this->session, $user, '/admin');
    }

    protected function tearDown(): void
    {
        if (isset($this->unitOfWork) && null !== $this->user) {
            $this->unitOfWork->clear();
            if ($managed = static::getContainer()->get(Repositories::class)->of($this->user::class)->find($this->user->getId())) {
                $this->unitOfWork->remove($managed);
                $this->unitOfWork->flush();
            }
        }
        parent::tearDown();
        $this->releaseWhatItHolds();
    }

    /** @return iterable<string, array{string, string, string}> the page, what its list is called in the form, its mark */
    public static function lists(): iterable
    {
        yield 'a group\'s roles' => ['/admin/users/groups/new', 'roles', 'data-array-field'];
        yield 'a quote\'s lines' => ['/admin/quotes/new', 'lines', 'data-collection-field'];
        yield 'an option group\'s options' => ['/admin/option-groups/new', 'options', 'data-collection-field'];
        yield 'an attribute set\'s fields' => ['/admin/attribute-sets/new', 'fields', 'data-collection-field'];
    }

    /** @dataProvider lists */
    public function testTheButtonFindsTheEntryItAdds(string $path, string $name, string $mark): void
    {
        $request = Request::create($path);
        $request->cookies->set($this->session->getName(), $this->session->getId());
        $response = static::$kernel->handle($request);
        if (404 === $response->getStatusCode()) {
            self::markTestSkipped($path.' is a screen of a bundle this host does not have.');
        }
        $this->assertSame(200, $response->getStatusCode());

        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8">'.$response->getContent());
        $page = new \DOMXPath($document);

        $list = $page->query('//*[@'.$mark.'][substring(@name, string-length(@name) - '.(\strlen($name) + 1).') = "['.$name.']"]');
        $this->assertSame(1, $list->length, 'the list carries what its script reads');
        $this->assertStringContainsString('['.$name.'][__prototype__]', $list->item(0)->getAttribute('data-prototype'), 'the entry to add');
        $this->assertSame(1, $page->query('.//button[contains(@class, "-add-button")]', $list->item(0))->length, 'the button is inside it');

        // One label, one row.
        $row = $page->query('ancestor::div[contains(concat(" ", @class, " "), " form-row ")][1]', $list->item(0))->item(0);
        $this->assertNotNull($row);
        $this->assertSame(1, $page->query('.//*[contains(@class, "label-wrapper")]', $row)->length);
    }
}
