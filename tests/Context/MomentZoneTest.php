<?php

namespace Tests\Base\Admin\Context;

use Base\Admin\Context\MomentZone;
use Base\Admin\Controller\Crud\RedirectionCrudController;
use Base\Admin\Filter\Filters;
use Base\Admin\Form\FieldFormBuilder;
use Base\Admin\Router\AdminRouteRegistry;
use Base\Contract\UnitOfWork;
use Base\Database\Repository\Repositories;
use Base\Entity\Layout\Redirection;
use Base\Entity\Layout\TextOverride;
use Base\Entity\Thread;
use Base\Entity\User;
use Base\Field\DateTimeField;
use Base\Field\DateTimePickerField;
use Base\Field\FieldInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Tests\Base\Admin\FirewallSessionTrait;
use Tests\Base\Admin\ReleasesWhatItHolds;

/**
 * The moments a record keeps (columns written in UTC) read and typed in one zone on every screen: the visitor's (PHP's
 * default, set from their cookie) or, not known, the application's (date.timezone). The lists showed UTC whatever the
 * visitor, and the forms UTC too for one whose zone is not known. Nothing stored moves, and neither does a wall clock
 * (datetime_immutable) nor a day.
 *
 * Whole requests for the list and the record, through the host application's kernel (the omnibase harness).
 */
class MomentZoneTest extends KernelTestCase
{
    use ReleasesWhatItHolds;
    use FirewallSessionTrait;

    private const PARIS = 'Europe/Paris';

    private ?UnitOfWork $unitOfWork = null;
    private string $iniZone;
    private string $phpZone;
    /** @var object[] */
    private array $written = [];

    protected function setUp(): void
    {
        $this->iniZone = (string) \ini_get('date.timezone');
        $this->phpZone = date_default_timezone_get();
        if (!class_exists('App\\Kernel') || !class_exists('App\\Entity\\User')) {
            self::markTestSkipped('Requires a host application (the omnibase harness).');
        }

        self::bootKernel();
        $_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] ??= 'phpunit';
        $this->unitOfWork = static::getContainer()->get(UnitOfWork::class);
        $this->zones(self::PARIS, 'UTC');
    }

    protected function tearDown(): void
    {
        if (null !== $this->unitOfWork) {
            $this->unitOfWork->clear();
            foreach ($this->written as $record) {
                if ($managed = static::getContainer()->get(Repositories::class)->of($record::class)->find($record->getId())) {
                    $this->unitOfWork->remove($managed);
                }
            }
            $this->unitOfWork->flush();
        }
        ini_set('date.timezone', $this->iniZone);
        date_default_timezone_set($this->phpZone);
        parent::tearDown();
        $this->releaseWhatItHolds();
    }

    public function testTheZone(): void
    {
        $this->assertSame(self::PARIS, MomentZone::current()->getName(), 'the visitor\'s is not known: the application\'s');
        $this->zones(self::PARIS, 'Asia/Tokyo');
        $this->assertSame('Asia/Tokyo', MomentZone::current()->getName(), 'the visitor\'s');
        $this->zones('UTC', 'UTC');
        $this->assertSame('UTC', MomentZone::current()->getName());
    }

    public function testAListAndARecordShowAMomentInTheZone(): void
    {
        $redirection = new Redirection('/moment-'.bin2hex(random_bytes(4)), '/new');
        (new \ReflectionProperty(Redirection::class, 'lastHitAt'))->setValue($redirection, new \DateTimeImmutable('2026-01-15 23:30', new \DateTimeZone('UTC')));
        $this->write($redirection);
        $cookie = $this->signIn();
        $registry = static::getContainer()->get(AdminRouteRegistry::class);
        $router = static::getContainer()->get('router');
        $pages = [
            $router->generate($registry->getRouteName(RedirectionCrudController::class, 'index'), ['query' => ltrim($redirection->getSource(), '/')]),
            $router->generate($registry->getRouteName(RedirectionCrudController::class, 'detail'), ['entityId' => $redirection->getId()]),
        ];

        foreach ([[self::PARIS, 'UTC', '2026-01-16 00:30'], [self::PARIS, 'America/New_York', '2026-01-15 18:30'], ['UTC', 'UTC', '2026-01-15 23:30']] as [$application, $visitor, $shown]) {
            foreach ($pages as $page) {
                $this->zones($application, $visitor);
                $request = Request::create($page);
                $request->cookies->add($cookie);
                $response = static::$kernel->handle($request);

                $this->assertSame(200, $response->getStatusCode(), $page);
                $this->assertStringContainsString($shown, (string) $response->getContent(), $page.' for '.$visitor);
            }
        }
    }

    public function testAFormShowsAndReadsAMomentInTheZone(): void
    {
        foreach ([DateTimeField::new('publishedAt'), DateTimePickerField::new('publishedAt')] as $field) {
            $stored = new \DateTime('2026-01-15 23:30', new \DateTimeZone('UTC'));
            $thread = new Thread();
            $thread->setPublishedAt($stored);

            $form = $this->form($thread, $field);
            $shown = str_replace('T', ' ', $form->get('publishedAt')->getViewData());
            $this->assertStringStartsWith('2026-01-16 00:30', $shown, $field::class);

            $form->submit(['publishedAt' => $form->get('publishedAt')->getViewData()]);
            $this->assertSame($stored->getTimestamp(), $thread->getPublishedAt()->getTimestamp(), 'saved untouched, it does not move');

            $this->form($thread, $field)->submit(['publishedAt' => str_replace('00:30', '09:00', $form->get('publishedAt')->getViewData())]);
            $this->assertSame('2026-01-16 08:00', \DateTimeImmutable::createFromInterface($thread->getPublishedAt())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i'), 'nine o\'clock in Paris');
        }
    }

    public function testAVisitorsKnownZoneIsTheFormsAsBefore(): void
    {
        $this->zones(self::PARIS, 'America/New_York');
        $thread = new Thread();
        $thread->setPublishedAt(new \DateTime('2026-01-15 23:30', new \DateTimeZone('UTC')));

        $form = $this->form($thread, DateTimePickerField::new('publishedAt'));
        $this->assertSame('2026-01-15 18:30', $form->get('publishedAt')->getViewData());
        $this->assertNull($form->get('publishedAt')->getConfig()->getOption('view_timezone'));
    }

    public function testADayAndAWallClockAreNotConverted(): void
    {
        $user = new \App\Entity\User();
        $user->setBirthdate(new \DateTime('1990-03-01 00:00', new \DateTimeZone('UTC')));
        $birthdate = DateTimePickerField::new('birthdate')->setFormTypeOption('format', 'yyyy-MM-dd')
            ->setFormTypeOption('datetimepicker', ['enableTime' => false, 'dateFormat' => 'Y-m-d']);
        foreach (['America/New_York', self::PARIS] as $application) {
            $this->zones($application, 'UTC');
            $this->assertSame('1990-03-01', $this->form($user, $birthdate)->get('birthdate')->getViewData());
        }

        $override = new TextOverride();
        $booked = DateTimePickerField::new('updatedAt')->setFormTypeOption('input', 'datetime_immutable')->setDisabled();
        $this->assertSame($override->getUpdatedAt()->format('Y-m-d H:i'), $this->form($override, $booked)->get('updatedAt')->getViewData());
    }

    public function testADateFiltersDaysAreThoseTheListShows(): void
    {
        $redirection = new Redirection('/moment-'.bin2hex(random_bytes(4)), '/new');
        (new \ReflectionProperty(Redirection::class, 'lastHitAt'))->setValue($redirection, new \DateTimeImmutable('2026-01-15 23:30', new \DateTimeZone('UTC')));
        $this->write($redirection);

        $list = new class() extends RedirectionCrudController {
            public function configureFilters(Filters $filters): Filters
            {
                return $filters->add('lastHitAt');
            }

            public static function getEntityFqcn(): string
            {
                return Redirection::class;
            }

            /** @return list<int|null> the records of that day, as the list finds them */
            public function idsOf(string $day): array
            {
                $match = $this->getFiltersConfig()->get('lastHitAt')?->match(['from' => $day, 'to' => $day]);

                return array_map(static fn (Redirection $found) => $found->getId(), iterator_to_array($this->repositories->of(Redirection::class)->findBy([$match]), false));
            }
        };
        $list->setPersistence($this->unitOfWork, static::getContainer()->get(Repositories::class));

        $this->assertContains($redirection->getId(), $list->idsOf('2026-01-16'));
        $this->assertNotContains($redirection->getId(), $list->idsOf('2026-01-15'));
        $this->zones(self::PARIS, 'America/New_York');
        $this->assertContains($redirection->getId(), $list->idsOf('2026-01-15'));
    }

    /** The application's zone (its PHP configuration) and the visitor's (what omnibase sets for the request). */
    private function zones(string $application, string $visitor): void
    {
        ini_set('date.timezone', $application);
        date_default_timezone_set($visitor);
    }

    private function form(object $record, FieldInterface $field): FormInterface
    {
        return static::getContainer()->get(FieldFormBuilder::class)->createForm($record, [$field], formOptions: ['csrf_protection' => false]);
    }

    private function write(object $record): void
    {
        $this->unitOfWork->persist($record);
        $this->unitOfWork->flush();
        $this->written[] = $record;
    }

    /** @return array<string, string> the session's cookie of a superadmin */
    private function signIn(): array
    {
        $user = new \App\Entity\User();
        $name = 'moment'.bin2hex(random_bytes(4));
        if (method_exists($user, 'setUsername')) {
            $user->setUsername($name);
        }
        $user->setEmail($name.'@example.org');
        $user->setPlainPassword('test-'.$name);
        $user->setRoles(['ROLE_SUPERADMIN']);
        $this->write($user);

        $session = static::getContainer()->get('session.factory')->createSession();
        self::signInto($session, $user, '/admin');

        return [$session->getName() => $session->getId()];
    }
}
