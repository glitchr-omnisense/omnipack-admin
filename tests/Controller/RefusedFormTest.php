<?php

namespace Tests\Base\Admin\Controller;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Base\Admin\BrowsesTheAdminTrait;

/**
 * A form of the back office sent back refused says so in its first line, with a link to the first wrong field (the
 * layout's script puts the focus there): the page came back at its top, and the only message was under a field further
 * down. A form that was not sent says nothing.
 */
final class RefusedFormTest extends KernelTestCase
{
    use BrowsesTheAdminTrait;

    public function testAFormThatWasNotSentSaysNothing(): void
    {
        $user = $this->account('ROLE_ADMIN', 'ROLE_SUPERADMIN');
        $this->signIn($user);

        foreach (['/admin/users/new', '/admin/users/'.$user->getUsername().'/edit', '/admin/settings'] as $path) {
            $response = $this->browse($path);
            self::assertSame(200, $response->getStatusCode(), $path);
            self::assertSame(0, self::page($response)->query('//*[@data-form-refused]')->length, $path);
        }
    }

    public function testARefusedFormSaysHowManyPointsAndLeadsToTheFirst(): void
    {
        $user = $this->account('ROLE_ADMIN', 'ROLE_SUPERADMIN');
        $taken = $this->account('ROLE_USER')->getEmail();
        $this->signIn($user);
        $path = '/admin/users/'.$user->getUsername().'/edit';
        $fields = self::fields(self::page($this->browse($path)), 'crud_form[email]');
        $words = static::getContainer()->get('translator');

        $response = $this->browse($path, self::body(['crud_form[email]' => $taken] + $fields));
        self::assertSame(422, $response->getStatusCode());
        $page = self::page($response);
        $line = $page->query('//form[@id="admin-form"]/*[@data-form-refused]');
        self::assertSame(1, $line->length);
        self::assertSame('alert', $line->item(0)->getAttribute('role'));
        self::assertSame($words->trans('form.refused', [], 'admin').' '.$words->trans('form.points', ['%count%' => 1], 'admin'), trim(preg_replace('/\s+/', ' ', $line->item(0)->textContent)));
        self::assertSame('crud_form_email', $line->item(0)->getAttribute('data-form-refused'));
        self::assertSame('#crud_form_email', $page->query('.//a', $line->item(0))->item(0)?->getAttribute('href'));
        self::assertSame(1, $page->query('//*[@id="crud_form_email"]')->length, 'the field it leads to');
        self::assertSame(0, $page->query('//*[@data-form-refused]/preceding::div[contains(@class, "form-row")]')->length, 'before the fields');

        self::assertSame($taken, $page->query('//*[@name="crud_form[email]"]')->item(0)?->getAttribute('value'), 'what was typed is still there');

        // Two: in the order of the form, the first is the one it leads to.
        $response = $this->browse($path, self::body(['crud_form[email]' => $taken, 'crud_form[plainPassword][plain]' => 'ab', 'crud_form[plainPassword][plain_repeater]' => 'ab'] + $fields));
        self::assertSame(422, $response->getStatusCode(), 'still signed in: it is their own account they were correcting');
        $page = self::page($response);
        $line = $page->query('//*[@data-form-refused]')->item(0);
        self::assertStringContainsString($words->trans('form.points', ['%count%' => 2], 'admin'), $line->textContent);
        self::assertSame('crud_form_email crud_form_plainPassword', $line->getAttribute('data-form-refused'));
        self::assertSame('#crud_form_email', $page->query('.//a', $line)->item(0)?->getAttribute('href'));
        // Each has its message beside it, the password's too (a field of two inputs gave it to the form).
        self::assertSame(0, $page->query('//form[@id="admin-form"]/div[@class="form-errors"]')->length, 'none left at the top');
        foreach (['crud_form[email]', 'crud_form[plainPassword][plain]'] as $name) {
            $message = $page->query('//*[@name="'.$name.'"]/ancestor::div[contains(concat(" ", @class, " "), " form-row ")][1]//div[contains(@class, "form-errors")]');
            self::assertNotSame('', trim((string) $message->item(0)?->textContent), $name);
        }
    }

    /** The form's own message (its token run out) is under the line: there is no field to go to. */
    public function testAMessageOfTheFormItselfHasNoFieldToGoTo(): void
    {
        $user = $this->account('ROLE_ADMIN', 'ROLE_SUPERADMIN');
        $this->signIn($user);
        $path = '/admin/users/'.$user->getUsername().'/edit';
        $fields = self::fields(self::page($this->browse($path)), 'crud_form[email]');

        $response = $this->browse($path, self::body(['crud_form[_csrf_token]' => 'run-out'] + $fields));
        self::assertSame(422, $response->getStatusCode());
        $page = self::page($response);
        $line = $page->query('//*[@data-form-refused]');
        self::assertSame(1, $line->length);
        self::assertSame(0, $page->query('.//a', $line->item(0))->length);
        self::assertSame('', $line->item(0)->getAttribute('data-form-refused'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function languages(): iterable
    {
        yield 'fr' => ['fr', 'Rien n\'est enregistré : 1 point à corriger', 'Rien n\'est enregistré : 3 points à corriger'];
        yield 'en' => ['en', 'Nothing is saved: 1 thing to correct', 'Nothing is saved: 3 things to correct'];
        yield 'de' => ['de', 'Nichts wurde gespeichert: 1 Angabe zu korrigieren', 'Nichts wurde gespeichert: 3 Angaben zu korrigieren'];
        yield 'ja' => ['ja', '保存されていません： 修正が必要な項目：1件', '保存されていません： 修正が必要な項目：3件'];
    }

    /** @dataProvider languages */
    public function testItsWords(string $language, string $one, string $three): void
    {
        $words = static::getContainer()->get('translator');
        foreach ([1 => $one, 3 => $three] as $count => $sentence) {
            self::assertSame($sentence, $words->trans('form.refused', [], 'admin', $language).' '.$words->trans('form.points', ['%count%' => $count], 'admin', $language));
        }
    }
}
