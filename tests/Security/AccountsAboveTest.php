<?php

namespace Tests\Base\Admin\Security;

use Base\Admin\Config\Action;
use Base\Admin\Config\Actions;
use Base\Entity\User;
use Base\Entity\User\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Base\Admin\BrowsesTheAdminTrait;

/**
 * The accounts' screens where a site opens them to its administrators: an account above theirs is neither edited nor
 * deleted there (its e-mail and its password given, they would sign in as it), and no role they do not hold is given, to
 * themselves either. By default these screens are the super-administrator's to write, for whom nothing changes.
 */
final class AccountsAboveTest extends KernelTestCase
{
    use BrowsesTheAdminTrait { setUp as private openTheHost; tearDown as private closeTheHost; }

    private const OPENED = [Action::NEW, Action::EDIT, Action::DELETE, Action::BATCH_DELETE, Action::SAVE_AND_RETURN];

    /** @var array<string, string> */
    private array $permissions = [];

    protected function setUp(): void
    {
        $this->openTheHost();
        // As #[OpenToAdmins] on the site's own screen.
        $this->permissions = Actions::$defaultPermissions;
        foreach (self::OPENED as $action) {
            Actions::$defaultPermissions[$action] = 'ROLE_ADMIN';
        }
    }

    protected function tearDown(): void
    {
        Actions::$defaultPermissions = $this->permissions;
        $this->closeTheHost();
    }

    public function testAnAccountAboveIsNeitherEditedNorDeleted(): void
    {
        $member = $this->account('ROLE_USER');
        $above = $this->account('ROLE_ADMIN', 'ROLE_SUPERADMIN');
        $this->signIn($this->account('ROLE_ADMIN'));

        $page = self::page($list = $this->browse('/admin/users'));
        self::assertSame(200, $list->getStatusCode());
        self::assertSame(1, $page->query('//a[@href="'.self::edit($member).'"]')->length, 'a member\'s row has its button');
        self::assertSame(0, $page->query('//a[@href="'.self::edit($above).'"]')->length, 'the other has none');
        self::assertSame(1, $page->query('//button[@formaction="/admin/users/'.$member->getId().'/delete"]')->length);
        self::assertSame(0, $page->query('//button[@formaction="/admin/users/'.$above->getId().'/delete"]')->length);

        self::assertSame(403, $this->browse(self::edit($above))->getStatusCode(), 'the form');
        $fields = $this->form($member);
        $answer = $this->browse(self::edit($above), self::body(['crud_form[email]' => 'taken@example.org', 'crud_form[plainPassword][plain]' => 'a-password-given', 'crud_form[plainPassword][plain_repeater]' => 'a-password-given'] + $fields));
        self::assertSame(403, $answer->getStatusCode(), 'the form sent');

        $token = $page->query('//form[@action="/admin/users/batch-delete"]//input[@name="_token"]')->item(0)->getAttribute('value');
        self::assertSame(403, $this->browse('/admin/users/'.$above->getId().'/delete', ['_token' => $token])->getStatusCode(), 'deleted');
        $this->browse('/admin/users/batch-delete', ['_token' => $token, 'batchIds' => [$above->getId()]]);

        $stored = $this->stored(User::class, $above->getId());
        self::assertNotNull($stored, 'still there');
        self::assertSame([$above->getEmail(), $above->getPassword()], [$stored->getEmail(), $stored->getPassword()]);
    }

    public function testTheOthersAreEditedAsBefore(): void
    {
        $member = $this->account('ROLE_USER');
        $admin = $this->account('ROLE_ADMIN');
        $this->signIn($admin);

        foreach (['a member' => $member, 'their own' => $admin] as $who => $user) {
            $address = 'corrected'.bin2hex(random_bytes(3)).'@example.org';
            self::assertTrue($this->browse(self::edit($user), self::body(['crud_form[email]' => $address] + $this->form($user)))->isRedirect(), $who);
            self::assertSame($address, $this->stored(User::class, $user->getId())->getEmail(), $who);
        }
    }

    public function testARoleTheyDoNotHoldIsNotGiven(): void
    {
        $member = $this->account('ROLE_USER');
        $admin = $this->account('ROLE_ADMIN');
        $this->signIn($admin);

        foreach (['a member' => $member, 'their own' => $admin] as $who => $user) {
            $answer = $this->browse(self::edit($user), self::body(['crud_form[roles][choice][]' => ['ROLE_ADMIN', 'ROLE_SUPERADMIN']] + $this->form($user)));
            self::assertSame(403, $answer->getStatusCode(), $who);
            self::assertNotContains('ROLE_SUPERADMIN', $this->stored(User::class, $user->getId())->getRoles(), $who);
        }

        // Nor by a group, whose members have its roles.
        $group = (new Group())->setRoles(['ROLE_SUPERADMIN']);
        $group->setName('Above');
        self::unitOfWork()->persist($group);
        self::unitOfWork()->flush();
        $this->made[] = [Group::class, $group->getId()];
        self::assertSame(403, $this->browse('/admin/users/groups/'.$group->getId().'/edit')->getStatusCode(), 'a group above');
    }

    public function testTheSuperAdministratorWritesAsBefore(): void
    {
        Actions::$defaultPermissions = $this->permissions;
        $member = $this->account('ROLE_USER');
        $colleague = $this->account('ROLE_ADMIN', 'ROLE_SUPERADMIN');
        $this->signIn($this->account('ROLE_ADMIN', 'ROLE_SUPERADMIN'));

        self::assertSame(200, $this->browse(self::edit($colleague))->getStatusCode());
        $answer = $this->browse(self::edit($member), self::body(['crud_form[roles][choice][]' => ['ROLE_ADMIN', 'ROLE_SUPERADMIN']] + $this->form($member)));
        self::assertTrue($answer->isRedirect(), (string) $answer->getStatusCode());
        self::assertContains('ROLE_SUPERADMIN', $this->stored(User::class, $member->getId())->getRoles());

        // Who holds their role and one more is above them.
        $editor = $this->account('ROLE_ADMIN', 'ROLE_SUPERADMIN', 'ROLE_EDITOR');
        self::assertSame(403, $this->browse(self::edit($editor))->getStatusCode());
    }

    /** @return array<string, string|list<string>> the account's form, read as it is printed */
    private function form(User $user): array
    {
        $response = $this->browse(self::edit($user));
        self::assertSame(200, $response->getStatusCode(), self::edit($user));

        return self::fields(self::page($response), 'crud_form[email]');
    }

    private static function edit(User $user): string
    {
        return '/admin/users/'.$user->getUsername().'/edit';
    }
}
