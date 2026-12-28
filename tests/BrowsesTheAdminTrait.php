<?php

namespace Tests\Base\Admin;

use Base\Contract\UnitOfWork;
use Base\Database\Repository\Repositories;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The back office as somebody signed in goes through it: a page asked, its form read as a browser reads it, sent back
 * with what they change - whole requests, each in a kernel of its own.
 */
trait BrowsesTheAdminTrait
{
    use FirewallSessionTrait;
    use ReleasesWhatItHolds;

    /** @var array<string, string> */
    private array $cookies = [];

    /** @var list<array{0: class-string, 1: mixed}> what tearDown() removes */
    private array $made = [];

    /** @var (\Closure(): void)|null what the application adds of its own to each kernel browse() starts */
    private ?\Closure $application = null;

    protected function setUp(): void
    {
        if (!class_exists('App\\Kernel') || !class_exists('App\\Entity\\User')) {
            self::markTestSkipped('Requires a host application (the omnibase harness).');
        }
        self::bootKernel();
        $_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] ??= 'phpunit';
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        foreach (array_reverse($this->made) as [$class, $id]) {
            if ($record = $this->stored($class, $id)) {
                self::unitOfWork()->remove($record);
            }
        }
        self::unitOfWork()->flush();
        parent::tearDown();
        $this->releaseWhatItHolds();
    }

    private static function unitOfWork(): UnitOfWork
    {
        return static::getContainer()->get(UnitOfWork::class);
    }

    /** What the database holds. */
    private function stored(string $class, mixed $id): ?object
    {
        self::unitOfWork()->clear();

        return static::getContainer()->get(Repositories::class)->of($class)->find($id);
    }

    private function account(string ...$roles): \App\Entity\User
    {
        $name = 'account'.bin2hex(random_bytes(4));
        $user = new \App\Entity\User();
        method_exists($user, 'setUsername') && $user->setUsername($name);
        $user->setEmail($name.'@example.org');
        $user->setPlainPassword('test-'.$name);
        $user->setRoles($roles);
        self::unitOfWork()->persist($user);
        self::unitOfWork()->flush();
        $this->made[] = [$user::class, $user->getId()];

        return $user;
    }

    private function signIn(object $user): void
    {
        $session = static::getContainer()->get('session.factory')->createSession();
        self::signInto($session, $user, '/admin');
        $this->cookies = [$session->getName() => $session->getId()];
    }

    /** @param array<string, mixed>|null $post */
    private function browse(string $path, ?array $post = null, ?string $json = null): Response
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->application?->__invoke();
        $request = Request::create($path, null === $post && null === $json ? 'GET' : 'POST', $post ?? [], [], [], null === $json ? [] : ['CONTENT_TYPE' => 'application/json'], $json);
        foreach ($this->cookies as $name => $value) {
            $request->cookies->set($name, $value);
        }
        $response = static::$kernel->handle($request);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $response;
    }

    private static function page(Response $response): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8">'.$response->getContent());

        return new \DOMXPath($document);
    }

    /**
     * The fields of the page's form that holds this one, by their full names, as a browser would send them untouched.
     *
     * @return array<string, string|list<string>>
     */
    private static function fields(\DOMXPath $page, string $name): array
    {
        $form = $page->query('//form[.//*[@name="'.$name.'"]]')->item(0) ?? self::fail('No form with a field '.$name);
        $fields = [];
        foreach ($page->query('.//input[@name] | .//select[@name] | .//textarea[@name]', $form) as $field) {
            $key = $field->getAttribute('name');
            if ($field->hasAttribute('disabled')) {
                continue;
            }
            if ('select' === $field->nodeName) {
                $selected = [];
                foreach ($page->query('.//option[@selected]', $field) as $option) {
                    $selected[] = $option->getAttribute('value');
                }
                if ($field->hasAttribute('multiple')) {
                    $fields[$key] = $selected;
                } else {
                    $fields[$key] = $selected[0] ?? $page->query('.//option', $field)->item(0)?->getAttribute('value') ?? '';
                }
            } elseif ('textarea' === $field->nodeName) {
                $fields[$key] = $field->textContent;
            } elseif (!\in_array($field->getAttribute('type'), ['file', 'submit', 'button', 'image'], true) && (!\in_array($field->getAttribute('type'), ['checkbox', 'radio'], true) || $field->hasAttribute('checked'))) {
                $fields[$key] = $field->getAttribute('value');
            }
        }

        return $fields;
    }

    /**
     * Fields by their full names as the body of a request ("user[email]" => user: {email: ...}).
     *
     * @param array<string, string|list<string>> $fields
     *
     * @return array<string, mixed>
     */
    private static function body(array $fields): array
    {
        $pairs = [];
        foreach ($fields as $name => $value) {
            foreach ((array) $value as $one) {
                $pairs[] = urlencode($name).'='.urlencode($one);
            }
        }
        parse_str(implode('&', $pairs), $body);

        return $body;
    }
}
