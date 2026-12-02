<?php

namespace Base\Admin\Attribute;

/**
 * One more route of a CRUD, next to index/new/edit/...: AdminRouteLoader
 * mounts it under the CRUD's own slug, named like the built-ins
 * (admin_url(controller, name) finds it), and AdminActionSubscriber runs the
 * CRUD's gate before it - the entity permission, the action's own
 * permission, a disabled action's 404 and, for a route that writes, the
 * CSRF token.
 *
 * A page of its own, one class with __invoke() beside the CRUD
 * (src/Controller/Admin/<Entity>/<Action>.php), the CRUD keeping its
 * button in configureActions():
 *
 *     // ExchangeRateCrudController::configureActions()
 *     $actions->add(Actions::PAGE_INDEX, Action::new('refreshRates', 'Refresh the rates', 'fa-solid fa-rotate')
 *         ->createAsGlobalAction()
 *         ->linkToCrudAction('refreshRates')
 *         ->askConfirmation('Fetch today\'s rates now?'));
 *
 *     // ExchangeRate/RefreshRates.php
 *     #[CrudAction('/refresh', crud: ExchangeRateCrudController::class)]
 *     final class RefreshRates extends AbstractCrudAction
 *     {
 *         public function __construct(private readonly ExchangeRates $rates) {}
 *
 *         public function __invoke(): Response
 *         {
 *             // gate and CSRF token already checked
 *             $this->rates->refresh();
 *             $this->addFlash('success', 'Rates refreshed.');
 *
 *             return $this->redirectToIndex();
 *         }
 *     }
 *
 * Its name is `name:`, or the class's short name with a lower-case first
 * letter (RefreshRates: "refreshRates") - what linkToCrudAction(),
 * #[OpenToAdmins(actions: [...])], Actions::setPermission() and the route
 * name (admin_crud_<slug>_<name>) use. On a public method of the CRUD
 * itself (the 2.2 way, #[AdminAction] then), the method's name is the
 * action's name and `crud:`/`name:` are not used.
 *
 * A path holding {entityId} makes it a record's action: __invoke() takes
 * `string $entityId` and loads it with $this->findEntity($entityId) (the
 * id, slug or uuid the admin links with). The Action is then an entity
 * action (the default type) on the index/detail/edit pages.
 *
 * A route that takes no GET (the default is POST alone) renders as a small
 * form - its CSRF token, one submit button, the Action's confirmation
 * question if any - instead of a link. The token id is tokenId($name):
 * "admin-action-<name>", posted as `_token` (or an X-CSRF-Token header).
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_CLASS)]
class CrudAction
{
    public const TOKEN_PREFIX = 'admin-action-';

    /**
     * @param string|null       $path         relative to the CRUD's own URL, "/refresh" or "/{entityId}/publish";
     *                                        null derives "/<kebab-cased name>"
     * @param string[]          $methods      HTTP methods the route accepts
     * @param bool              $csrf         check the token before the action runs (writing methods only);
     *                                        false leaves it to the action
     * @param array             $requirements extra route requirements ({entityId} already has one)
     * @param class-string|null $crud         on a class: the CRUD controller it belongs to (required there)
     * @param string|null       $name         on a class: the action's name, lcfirst of the class's short name by default
     */
    public function __construct(
        public readonly ?string $path = null,
        public readonly array $methods = ['POST'],
        public readonly bool $csrf = true,
        public readonly array $requirements = [],
        public readonly ?string $crud = null,
        public readonly ?string $name = null,
    ) {
    }

    /** @var array<string, CrudAction|null> "controller::method" or class => attribute */
    private static array $cache = [];

    /**
     * The attribute on $controllerFqcn::$methodName (#[CrudAction] or the
     * deprecated #[AdminAction]), null for any other method (the built-in
     * actions included). A class action is found through the registry -
     * AdminRouteRegistry::getCrudAction().
     */
    public static function of(string $controllerFqcn, string $methodName): ?self
    {
        $key = $controllerFqcn . '::' . $methodName;
        if (!\array_key_exists($key, self::$cache)) {
            $attribute = null;
            if (method_exists($controllerFqcn, $methodName)) {
                $attributes = (new \ReflectionMethod($controllerFqcn, $methodName))->getAttributes(self::class, \ReflectionAttribute::IS_INSTANCEOF);
                $attribute = [] !== $attributes ? $attributes[0]->newInstance() : null;
            }
            self::$cache[$key] = $attribute;
        }

        return self::$cache[$key];
    }

    /**
     * The attribute on the class $actionFqcn itself (a class action), null
     * when it carries none.
     */
    public static function ofClass(string $actionFqcn): ?self
    {
        if (!\array_key_exists($actionFqcn, self::$cache)) {
            $attributes = class_exists($actionFqcn) ? (new \ReflectionClass($actionFqcn))->getAttributes(self::class, \ReflectionAttribute::IS_INSTANCEOF) : [];
            self::$cache[$actionFqcn] = [] !== $attributes ? $attributes[0]->newInstance() : null;
        }

        return self::$cache[$actionFqcn];
    }

    /**
     * A class action's name: `name:`, or the class's short name with a
     * lower-case first letter.
     */
    public function nameFor(string $actionFqcn): string
    {
        return $this->name ?? lcfirst(substr($actionFqcn, (int) strrpos('\\' . $actionFqcn, '\\')));
    }

    public static function tokenId(string $name): string
    {
        return self::TOKEN_PREFIX . $name;
    }

    public function getPath(string $name): string
    {
        $path = $this->path ?? strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '-$1', $name));

        return '/' . ltrim($path, '/');
    }

    public function isEntityAction(): bool
    {
        return null !== $this->path && str_contains($this->path, '{entityId}');
    }

    /**
     * Whether a plain link can reach it - otherwise it renders as a form.
     */
    public function acceptsGet(): bool
    {
        return [] === $this->methods || \in_array('GET', array_map('strtoupper', $this->methods), true);
    }
}
