<?php

namespace Tests\Base\Admin\Form;

use Base\Admin\Form\FieldFormBuilder;
use Base\Entity\Thread\Comment;
use Base\Field\TextField;
use Base\Field\Type\CollectionType;
use Base\Field\Type\PasswordType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * A field's help is printed once: the "?" beside its label (omnibase's form2_label), or under the widget of a field
 * without a label. The form printed both, two "?" for one field.
 */
class FormHelpOnceTest extends KernelTestCase
{
    protected function setUp(): void
    {
        if (!class_exists('App\\Kernel')) {
            self::markTestSkipped('Requires a host application (the omnibase harness).');
        }

        self::bootKernel();
        $request = Request::create('/admin/things/new');
        $request->setSession(new Session(new MockArraySessionStorage()));
        static::getContainer()->get('request_stack')->push($request);
    }

    public function testEachFieldHasItsHelpOnce(): void
    {
        $builder = (new FieldFormBuilder(static::getContainer()->get('form.factory'), static::getContainer()->get(\Base\Contract\UnitOfWork::class)))
            ->createFormBuilder(new Comment(), [TextField::new('name', 'Name')->setHelp('Help of the name.')], formOptions: ['csrf_protection' => false]);
        $builder
            ->add('bare', TextType::class, ['mapped' => false, 'label' => false, 'help' => 'Help of the bare one.'])
            ->add('silent', TextType::class, ['mapped' => false])
            ->add('lines', CollectionType::class, ['mapped' => false, 'help' => 'Help of the lines.', 'entry_type' => TextType::class, 'allow_add' => true])
            ->add('secret', PasswordType::class, ['mapped' => false, 'help' => 'Help of the secret.']);

        $html = static::getContainer()->get('twig')->createTemplate(
            "{% form_theme form with ['@Admin/crud/form_theme.html.twig'] %}".
            "<div class=\"form-grid\">{% for child in form %}{% include '@Admin/crud/_form_child.html.twig' with {child: child} only %}{% endfor %}</div>"
        )->render(['form' => $builder->getForm()->createView()]);
        $rows = \array_slice(explode('<div class="form-row"', $html), 1);

        $this->assertCount(5, $rows);
        foreach ([0 => 'Help of the name.', 1 => 'Help of the bare one.', 3 => 'Help of the lines.', 4 => 'Help of the secret.'] as $n => $help) {
            $this->assertSame(1, substr_count($rows[$n], $help), $help);
            $this->assertSame(1, substr_count($rows[$n], 'class="data-help"'), $help);
        }
        $this->assertStringNotContainsString('data-help', $rows[2], 'no help, no "?"');
    }
}
