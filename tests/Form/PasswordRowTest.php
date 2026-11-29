<?php

namespace Tests\Base\Admin\Form;

use Base\Admin\Form\FieldFormBuilder;
use Base\Field\PasswordField;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * omnibase's password in a CRUD form (crud/_form_child.html.twig): its theme
 * draws the whole row (password2_row) and has no widget block. Asked for its
 * label then its widget, the grid printed the compound widget instead - two
 * bare inputs, without the lock, the strength bars nor the hints (an account's
 * form, 29 Nov 2026). The row is printed whole, once.
 */
class PasswordRowTest extends KernelTestCase
{
    protected function setUp(): void
    {
        if (!class_exists('App\\Kernel') || !class_exists('App\\Entity\\User')) {
            self::markTestSkipped('Requires a host application (the omnibase harness).');
        }

        self::bootKernel();
        $request = Request::create('/admin/somewhere');
        $request->setSession(new Session(new MockArraySessionStorage()));
        static::getContainer()->get('request_stack')->push($request);
    }

    public function testThePasswordIsDrawnByItsOwnRow(): void
    {
        $form = (new FieldFormBuilder(static::getContainer()->get('form.factory'), static::getContainer()->get(\Base\Contract\UnitOfWork::class)))
            ->createForm(new \App\Entity\User(), [PasswordField::new('plainPassword')->setRequired(false)->setColumns(12)], formOptions: ['csrf_protection' => false]);

        $html = static::getContainer()->get('twig')->createTemplate(
            "{% form_theme form with ['@Admin/crud/form_theme.html.twig'] %}".
            "{% include '@Admin/crud/_form_child.html.twig' with {child: form.plainPassword} only %}"
        )->render(['form' => $form->createView()]);

        $this->assertSame(1, substr_count($html, 'class="form-row"'), 'one row of the grid');
        $this->assertSame(2, substr_count($html, 'type="password"'), 'the password and its confirmation');
        $this->assertSame(2, substr_count($html, 'input-group-text'), 'each with its lock');
        $this->assertStringContainsString('form-password-strength', $html, 'the strength bars');
        $this->assertStringContainsString('data-password-field', $html, 'the marker its script starts from');
        $this->assertSame(2, substr_count($html, '<label'), 'its two labels, and no third above them');
    }
}
