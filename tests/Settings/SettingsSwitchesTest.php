<?php

namespace Tests\Base\Admin\Settings;

use Base\Admin\Settings\SettingsSectionInterface;
use Base\Admin\Settings\SettingsSections;
use Base\Contract\UnitOfWork;
use Base\Database\Repository\Repositories;
use Base\Service\SecurityPolicy;
use Base\Service\SettingBag;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Tests\Base\Admin\FirewallSessionTrait;
use Tests\Base\Admin\ReleasesWhatItHolds;

/**
 * The switches of /admin/settings as a superadministrator saves them, whole requests through the host's kernel (the
 * omnibase harness): each shows what holds while nothing is stored for it, a page saved untouched stores nothing -
 * two-factor authentication and passkeys, on by default, were turned off for every account by it -, and what somebody
 * turns off or on is stored and obeyed.
 */
class SettingsSwitchesTest extends KernelTestCase
{
    use ReleasesWhatItHolds;
    use FirewallSessionTrait;

    private const FORM = '_base_layout_setting_list';
    private const PUBLIC_ACCESS = 'base.settings.access_restriction.public_access';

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
        $this->forget();

        $name = 'switches'.bin2hex(random_bytes(4));
        $user = new \App\Entity\User();
        if (method_exists($user, 'setUsername')) {
            $user->setUsername($name);
        }
        $user->setEmail($name.'@example.org');
        $user->setPlainPassword('test-'.$name);
        $user->setRoles(['ROLE_SUPERADMIN', 'ROLE_EDITOR']); // every field of the page, whatever the host's hierarchy
        $this->unitOfWork->persist($user);
        $this->unitOfWork->flush();
        $this->user = $user;

        $this->session = static::getContainer()->get('session.factory')->createSession();
        self::signInto($this->session, $user, '/admin/settings');
    }

    protected function tearDown(): void
    {
        if (isset($this->unitOfWork) && null !== $this->user) {
            $this->unitOfWork->clear();
            $this->forget();
            if ($managed = static::getContainer()->get(Repositories::class)->of($this->user::class)->find($this->user->getId())) {
                $this->unitOfWork->remove($managed);
                $this->unitOfWork->flush();
            }
        }
        parent::tearDown();
        $this->releaseWhatItHolds();
    }

    public function testAPageSavedUntouchedStoresNothing(): void
    {
        $page = $this->page();
        $this->assertTrue($this->isTicked($page, SecurityPolicy::TWO_FACTOR), 'on by default');
        $this->assertTrue($this->isTicked($page, SecurityPolicy::PASSKEYS), 'on by default');
        $this->assertTrue($this->isTicked($page, self::PUBLIC_ACCESS), 'the configuration opens the site');
        $this->assertFalse($this->isTicked($page, SecurityPolicy::TWO_FACTOR_MANDATORY));
        $this->assertFalse($this->isTicked($page, 'base.settings.maintenance'));

        $this->save($this->sent($page));

        $this->assertSame([], $this->stored(), 'no field of the page, of any section, holds a value nobody chose');
        $this->assertTrue($this->policy()->isTwoFactorAvailable());
        $this->assertTrue($this->policy()->arePasskeysAvailable());
        $this->assertTrue($this->isTicked($this->page(), SecurityPolicy::TWO_FACTOR), 'and it is still shown on');
    }

    public function testASwitchTurnedOffIsStoredAndObeyedThenStaysSo(): void
    {
        $this->save($this->sent($this->page(), [SecurityPolicy::TWO_FACTOR => false, SecurityPolicy::PASSKEYS => false]));
        $this->assertSame([SecurityPolicy::TWO_FACTOR => false, SecurityPolicy::PASSKEYS => false], $this->stored());
        $this->assertFalse($this->policy()->isTwoFactorAvailable());
        $this->assertFalse($this->policy()->arePasskeysAvailable());

        // Off on purpose: shown off, and left so by whoever saves the page after.
        $page = $this->page();
        $this->assertFalse($this->isTicked($page, SecurityPolicy::TWO_FACTOR));
        $this->save($this->sent($page));
        $this->assertSame([SecurityPolicy::TWO_FACTOR => false, SecurityPolicy::PASSKEYS => false], $this->stored());
        $this->assertFalse($this->policy()->isTwoFactorAvailable());

        $this->save($this->sent($this->page(), [SecurityPolicy::TWO_FACTOR => true]));
        $this->assertSame([SecurityPolicy::TWO_FACTOR => true, SecurityPolicy::PASSKEYS => false], $this->stored());
        $this->assertTrue($this->policy()->isTwoFactorAvailable());
    }

    public function testASwitchOffByDefaultIsTurnedOnThenOff(): void
    {
        $this->save($this->sent($this->page(), [SecurityPolicy::NEW_DEVICE_EMAIL => true]));
        $this->assertSame([SecurityPolicy::NEW_DEVICE_EMAIL => true], $this->stored());
        $this->assertTrue($this->policy()->isNewDeviceEmailEnabled());

        $this->save($this->sent($this->page(), [SecurityPolicy::NEW_DEVICE_EMAIL => false]));
        $this->assertSame([SecurityPolicy::NEW_DEVICE_EMAIL => false], $this->stored());
        $this->assertFalse($this->policy()->isNewDeviceEmailEnabled());
    }

    private function policy(): SecurityPolicy
    {
        return static::getContainer()->get(SecurityPolicy::class);
    }

    private function bag(): SettingBag
    {
        return static::getContainer()->get(SettingBag::class);
    }

    /** @return list<string> the paths of every section of the page */
    private function paths(): array
    {
        return array_keys(static::getContainer()->get(SettingsSections::class)->fields(SettingsSectionInterface::SETTINGS));
    }

    /** @return array<string, mixed> what the page's settings hold in the database, those that hold something */
    private function stored(): array
    {
        $stored = [];
        foreach ($this->paths() as $path) {
            foreach ($this->bag()->getRawScalar($path, false)?->getTranslations() ?? [] as $translation) {
                if (null !== $translation->getValueRaw()) {
                    $stored[$path] = $translation->getValueRaw();
                }
            }
        }

        return $stored;
    }

    private function forget(): void
    {
        foreach (array_keys($this->stored()) as $path) {
            $this->bag()->set($path, null);
        }
    }

    private function request(string $method, array $data = []): Response
    {
        $request = Request::create('/admin/settings', $method, $data);
        $request->cookies->set($this->session->getName(), $this->session->getId());

        return static::$kernel->handle($request);
    }

    private function page(): \DOMXPath
    {
        $response = $this->request('GET');
        $this->assertSame(200, $response->getStatusCode());
        $page = new \DOMDocument();
        @$page->loadHTML('<?xml encoding="utf-8">'.$response->getContent());

        return new \DOMXPath($page);
    }

    private function save(array $sent): void
    {
        $this->assertSame(302, $this->request('POST', $sent)->getStatusCode(), 'the page is saved');
        $this->bag()->clearAll();
    }

    private function isTicked(\DOMXPath $page, string $path): bool
    {
        $boxes = $page->query('//input[@type="checkbox"][contains(@name, "['.str_replace('.', '-', $path).'][value]")]');
        $this->assertSame(1, $boxes->length, $path.' is on the page');

        return $boxes->item(0)->hasAttribute('checked');
    }

    /**
     * What a browser sends for the page as it was drawn, but for the switches given.
     *
     * @param array<string, bool> $switches
     */
    private function sent(\DOMXPath $page, array $switches = []): array
    {
        $pairs = [];
        foreach ($page->query('//*[self::input or self::select or self::textarea][starts-with(@name, "'.self::FORM.'[")][not(@disabled)]') as $field) {
            $name = $field->getAttribute('name');
            $type = 'input' === $field->nodeName ? $field->getAttribute('type') : $field->nodeName;
            if ('checkbox' === $type || 'radio' === $type) {
                $ticked = $field->hasAttribute('checked');
                foreach ($switches as $path => $on) {
                    $ticked = str_contains($name, '['.str_replace('.', '-', $path).'][value]') ? $on : $ticked;
                }
                $values = $ticked ? [$field->getAttribute('value') ?: 'on'] : [];
            } elseif ('select' === $type) {
                $options = $page->query('.//option[@selected]', $field);
                if (0 === $options->length && !$field->hasAttribute('multiple')) {
                    $options = $page->query('(.//option)[1]', $field); // the browser's own choice
                }
                $values = array_map(static fn (\DOMElement $option): string => $option->getAttribute('value'), iterator_to_array($options));
            } elseif (\in_array($type, ['file', 'submit', 'button'], true)) {
                continue;
            } else {
                $values = ['textarea' === $type ? $field->textContent : $field->getAttribute('value')];
            }
            foreach ($values as $value) {
                $pairs[] = urlencode($name).'='.urlencode($value);
            }
        }
        parse_str(implode('&', $pairs), $sent);
        $this->assertArrayHasKey(self::FORM, $sent);

        return $sent;
    }
}
