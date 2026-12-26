<?php

namespace Tests\Base\Admin\Layout;

use PHPUnit\Framework\TestCase;

/**
 * A form's save bar (crud/_form.html.twig and page/_actions.html.twig, is-form-actions; its styles in
 * layout.html.twig): one row that scrolls sideways where the screen is narrower than its actions. The committing
 * action ends the row on a wide screen and starts it on a phone, where the end of the row is off the screen.
 */
final class SaveBarTest extends TestCase
{
    public function testTheCommittingActionComesFirstOnAPhone(): void
    {
        $css = self::styles();
        self::assertSame(1, preg_match('/@media \(max-width: 720px\) \{\s*(\.global-actions\.is-form-actions > \[data-primary-action\][^}]*\})\s*\}/', $css, $phone), 'the phone\'s own rule');
        $wide = str_replace($phone[0], '', $css);

        self::assertLessThan(self::order($wide, '[data-back-action]'), self::order($phone[1], '[data-primary-action]'), 'before "back to the list", the first of the row');
        self::assertGreaterThan(self::order($wide, 'button[type=submit]:not([data-primary-action])'), self::order($wide, '[data-primary-action]'), 'a wide screen keeps it at the end of the row');
    }

    public function testBothBarsMarkTheirCommittingAction(): void
    {
        foreach (['crud/_form.html.twig', 'page/_actions.html.twig'] as $template) {
            $bar = (string) file_get_contents(\dirname(__DIR__, 2).'/templates/'.$template);

            self::assertStringContainsString('is-form-actions', $bar, $template);
            self::assertStringContainsString('{% if isMainSave %} data-primary-action{% endif %}', $bar, $template);
        }
    }

    /** The layout's styles, its Twig comments out. */
    private static function styles(): string
    {
        return (string) preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents(\dirname(__DIR__, 2).'/templates/layout.html.twig'));
    }

    /** The place a rule gives those actions of the bar. */
    private static function order(string $css, string $actions): int
    {
        self::assertSame(1, preg_match('/\.global-actions\.is-form-actions > '.preg_quote($actions, '/').' \{ order: (-?\d+);/', $css, $rule), $actions);

        return (int) $rule[1];
    }
}
