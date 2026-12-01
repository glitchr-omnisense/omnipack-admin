<?php

namespace Base\Admin\Attribute;

/**
 * A public method of a CRUD controller registered as one more route of that
 * CRUD - #[CrudAction] under its 2.2 name, for a method alone.
 *
 * @deprecated since omnipack/admin 2.2, removed in 3.0: a class of its own
 *             with #[CrudAction(path, crud: XCrudController::class)] and
 *             __invoke() (see CrudAction and AbstractCrudAction), or
 *             #[CrudAction] on the method
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class AdminAction extends CrudAction
{
}
