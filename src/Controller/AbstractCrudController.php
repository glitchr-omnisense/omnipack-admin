<?php

namespace Base\Admin\Controller;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Attribute\OpenToAdmins;
use Base\Admin\Config\Action;
use Base\Database\Attribute\Alias;
use function Symfony\Component\Translation\t;
use Base\Admin\Config\Actions;
use Base\Admin\Config\Crud;
use Base\Admin\Context\AdminContext;
use Base\Admin\Context\MomentZone;
use Base\Field\DateTimePickerField;
use Base\Field\FieldDescriptor;
use Base\Field\FieldInterface;
use Base\Field\FieldValueResolver;
use Base\Field\IdField;
use Base\Admin\Form\FieldFormBuilder;
use Base\Admin\Router\AdminUrlGenerator;
use Base\Database\Mapping\EntityShape;
use Base\Database\Repository\Repositories;
use Base\Database\UnitOfWorks;
use Base\Service\Model\LinkableInterface;
use Base\Service\Model\Pagination;
use Base\Service\PaginatorInterface;
use Base\Database\Repository\Finder\Criterion;
use Base\Database\Repository\Finder\Group;
use Base\Database\Repository\Finder\Parser;
use Base\Entity\User;
use Base\Entity\User\Group as UserGroup;
use Base\Enum\UserRole;
use LogicException;
use Base\Contract\UnitOfWork;
use Omnibridge\Contract\Roles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Base\Admin\Router\AdminRouteRegistry;

/**
 * Direct, linear CRUD pipeline: every page is an ordinary controller action
 * calling overridable hooks - no event dispatch, no listener-side rendering.
 *
 * Every record is read and written through the persistence the site chose
 * (the core's Repositories and finder language, omnisense/omnibridge's
 * UnitOfWork): a list's conditions are indexCriteria()'s, a filter's are
 * Filter::match()'s, the writes are the *Record() hooks.
 */
abstract class AbstractCrudController extends AbstractController implements CrudControllerInterface
{
    /** The persistence chosen (base.persistence): the records' writes and lookups. */
    protected UnitOfWork $unitOfWork;
    protected Repositories $repositories;
    protected FieldFormBuilder $fieldFormBuilder;
    protected FieldValueResolver $fieldValueResolver;
    protected AdminUrlGenerator $adminUrlGenerator;
    protected AdminContext $adminContext;
    protected \Base\Admin\Menu\MenuBuilder $menuBuilder;
    protected \Base\Admin\Layout\LayoutStore $layoutStore;
    protected \Base\Admin\Router\AdminRouteRegistry $routeRegistry;
    protected \Base\Admin\Layout\PageCustomization $pageCustomization;

    #[Required]
    public function setAdminServices(
        FieldFormBuilder $fieldFormBuilder,
        FieldValueResolver $fieldValueResolver,
        AdminUrlGenerator $adminUrlGenerator,
        AdminContext $adminContext,
        \Base\Admin\Menu\MenuBuilder $menuBuilder,
        \Base\Admin\Layout\LayoutStore $layoutStore,
        \Base\Admin\Router\AdminRouteRegistry $routeRegistry,
        \Base\Admin\Layout\PageCustomization $pageCustomization,
    ): void {
        $this->fieldFormBuilder = $fieldFormBuilder;
        $this->fieldValueResolver = $fieldValueResolver;
        $this->adminUrlGenerator = $adminUrlGenerator;
        $this->adminContext = $adminContext;
        $this->menuBuilder = $menuBuilder;
        $this->layoutStore = $layoutStore;
        $this->routeRegistry = $routeRegistry;
        $this->pageCustomization = $pageCustomization;
    }

    /**
     * The persistence the site chose (omnisense/omnibridge's UnitOfWork, the core's Repositories), whatever keeps the
     * records behind them: they are found, written and removed through it, and the list is read through its
     * repositories, which answer the core's finder language for every class.
     */
    #[Required]
    public function setPersistence(UnitOfWork $unitOfWork, Repositories $repositories): void
    {
        $this->unitOfWork = $unitOfWork;
        $this->repositories = $repositories;
    }

    /**
     * What the persistence chosen maps of a class (the core's EntityShape, omnisense/omnibridge's Schema description of
     * it: fields and their types, associations, inheritance), whatever keeps the records.
     */
    protected function shape(string $class): EntityShape
    {
        return UnitOfWorks::shapes($this->unitOfWork)->shape($class);
    }

    /**
     * A record's fields as a page shows them, its moments in the back office's zone (MomentZone): the resolver
     * formats a date as it comes, and a moment comes from its column in UTC.
     *
     * @param iterable<FieldInterface|FieldDescriptor> $fields
     *
     * @return FieldDescriptor[]
     */
    private function resolveFields(iterable $fields, object $entity, string $page): array
    {
        $shapes = UnitOfWorks::shapes($this->unitOfWork);
        $shape = $shapes->has($entity) ? $shapes->shape($entity) : null;

        $resolved = $this->fieldValueResolver->resolveAll($fields, $entity, $page);
        foreach ($resolved as $field) {
            $value = $field->getValue();
            if (!$value instanceof \DateTimeInterface || !MomentZone::shows($field, $shape)) {
                continue;
            }

            $zone = $field->getCustomOption(DateTimePickerField::OPTION_TIMEZONE);
            $zone = \is_string($zone) ? new \DateTimeZone($zone) : MomentZone::current();
            // read by crud/field/datetime.html.twig, which writes the raw value itself
            $field->setCustomOption(DateTimePickerField::OPTION_TIMEZONE, $zone->getName());
            if (null === $field->getFormatValueCallable()) {
                $field->setFormattedValue($this->fieldValueResolver->formatValue(\DateTimeImmutable::createFromInterface($value)->setTimezone($zone)));
            }
        }

        return $resolved;
    }

    /** What the host's role hierarchy reaches (the core's Roles contract), asked by isAbove(). */
    public static function getSubscribedServices(): array
    {
        return parent::getSubscribedServices() + [Roles::class => '?'.Roles::class];
    }

    protected PaginatorInterface $paginator;

    /** omnibase's Paginator: the list's page, counted and sliced by the persistence chosen. */
    #[Required]
    public function setPaginator(PaginatorInterface $paginator): void
    {
        $this->paginator = $paginator;
    }

    protected ?TranslatorInterface $labelTranslator = null;

    #[Required]
    public function setLabelTranslator(?TranslatorInterface $translator = null): void
    {
        $this->labelTranslator = $translator;
    }

    /**
     * Convention: App\Controller\Admin\Crud\Xxx\YyyCrudController maps to
     * App\Entity\Xxx\Yyy. Override for non-conventional locations.
     * \Admin\Controller\Crud\: this bundle's screens of the core's entities
     * (Base\Admin\Controller\Crud\User\GroupCrudController for Base\Entity\User\Group).
     */
    public static array $crudNamespaceCandidates = ['\\Controller\\Crud\\', '\\Controller\\Admin\\Crud\\', '\\Admin\\Controller\\Crud\\', '\\Controller\\Backoffice\\Crud\\'];

    public static function getEntityFqcn(): string
    {
        $controllerFqcn = static::class;
        $entityBase = preg_replace('/CrudController$/', '', $controllerFqcn);

        foreach (static::$crudNamespaceCandidates as $namespace) {
            $entityFqcn = str_replace($namespace, '\\Entity\\', $entityBase);
            if ($entityFqcn !== $entityBase && class_exists($entityFqcn)) {
                return $entityFqcn;
            }
        }

        throw new LogicException(sprintf('Failed to guess the entity FQCN of "%s". Override getEntityFqcn().', $controllerFqcn));
    }

    public static function getPreferredIcon(): ?string
    {
        return null;
    }

    /**
     * Convention-based reverse lookup: entity FQCN (or instance) to its CRUD
     * controller FQCN. Mirrors getEntityFqcn(): each namespace candidate is
     * substituted for "\Entity\", trying the App\ variant before Base\.
     */
    public static function getCrudControllerFqcn(object|string|null $entity): ?string
    {
        $entityFqcn = \is_object($entity) ? \get_class($entity) : $entity;
        if (null === $entityFqcn || !class_exists($entityFqcn)) {
            return null;
        }

        // strip doctrine proxy prefix
        if (false !== ($pos = strrpos($entityFqcn, '\\__CG__\\'))) {
            $entityFqcn = substr($entityFqcn, $pos + 8);
        }

        // The registered controller first: an App\ override answers even
        // when it sits outside the namespace convention (the bundle one it
        // replaces is no longer registered, and linking to it throws).
        if (null !== $registered = AdminRouteRegistry::current()?->getControllerForEntity($entityFqcn)) {
            return $registered;
        }

        // App\ wins regardless of WHICH namespace candidate it lives under -
        // check every candidate's App\ variant before falling back to a
        // Base\/direct match, otherwise an early match on an earlier
        // candidate (e.g. the bundle's own Base\...\Backoffice\... default)
        // shadows a real override that only exists under a later candidate
        // (e.g. an app using \Controller\Admin\Crud\...).
        $fallback = null;
        foreach (static::$crudNamespaceCandidates as $namespace) {
            $controllerFqcn = str_replace('\\Entity\\', $namespace, $entityFqcn) . 'CrudController';

            $appVariant = preg_replace('/^Base\\\\/', 'App\\', $controllerFqcn);
            $baseVariant = preg_replace('/^App\\\\/', 'Base\\', $controllerFqcn);

            if (class_exists($appVariant)) {
                return self::declaredName($appVariant);
            }

            if (null === $fallback) {
                foreach (array_unique([$controllerFqcn, $baseVariant]) as $candidate) {
                    if (class_exists($candidate)) {
                        $fallback = self::declaredName($candidate);
                        break;
                    }
                }
            }
        }

        if (null !== $fallback) {
            return $fallback;
        }

        return null !== get_parent_class($entityFqcn) && false !== get_parent_class($entityFqcn)
            ? static::getCrudControllerFqcn(get_parent_class($entityFqcn))
            : null;
    }

    /**
     * The class a candidate name stands for: the core's BaseBundle declares each
     * class of a bundle under a swapped name too (Base\Admin\Controller\Crud\X
     * is also Base\Controller\Admin\Crud\X, a class_alias), which the
     * "\Controller\Admin\Crud\" candidate finds before this bundle's own
     * "\Admin\Controller\Crud\" - and AdminRouteRegistry knows the screens by
     * their declared names only ("... is not a registered admin CRUD controller").
     */
    private static function declaredName(string $class): string
    {
        return (new \ReflectionClass($class))->getName();
    }

    // -----------------------------------------------------------------
    // configuration hooks
    // -----------------------------------------------------------------

    /**
     * @return iterable<FieldInterface>
     */
    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id');
    }

    public function configureActions(Actions $actions): Actions
    {
        $actions = $actions->addDefaults();

        // Entities that expose a real front-end URL (Article, Destination,
        // Gallery, ...) get a "view on the live site" action for free - no
        // per-controller wiring needed, mirrors what every CRUD had under
        // the old EasyAdmin-based admin: a plug icon on index rows, a
        // "see online" entry in the edit/detail action bars.
        if (is_subclass_of(static::getEntityFqcn(), LinkableInterface::class)) {
            $seeOnline = fn () => Action::new(Action::GOTO, t('action.goto', domain: 'admin'), 'fa-solid fa-fw fa-plug')
                ->renderAsTooltip()
                ->targetBlank()
                ->linkToUrl(fn (object $entity) => $entity->__toLink() ?? '');

            $actions->add(Actions::PAGE_INDEX, $seeOnline());
            $actions->add(Actions::PAGE_EDIT, $seeOnline()->setIcon('fa-solid fa-fw fa-square-up-right'));
            $actions->add(Actions::PAGE_DETAIL, $seeOnline()->setIcon('fa-solid fa-fw fa-square-up-right'));
        }

        // Edit/detail get the full historical action bar: jump to detail,
        // delete, and previous/next record navigation (following the
        // default id ordering; the callables resolve lazily per entity at
        // render time, no query happens unless the page renders them).
        $actions->add(Actions::PAGE_EDIT, Action::new(Action::DETAIL, t('action.detail', domain: 'admin'), 'fa-solid fa-fw fa-magnifying-glass')
            ->setCssClass('action-detail')
            ->linkToCrudAction(Action::DETAIL));
        $actions->add(Actions::PAGE_EDIT, Action::new(Action::DELETE, t('action.delete', domain: 'admin'), 'fa-solid fa-fw fa-trash')
            ->setCssClass('action-delete text-danger')
            ->linkToCrudAction(Action::DELETE));

        foreach ([Actions::PAGE_EDIT, Actions::PAGE_DETAIL] as $page) {
            $actions->add($page, Action::new(Action::GOTO_PREV, t('action.goto_prev', domain: 'admin'), 'fa-solid fa-fw fa-angle-left')
                ->renderAsTooltip()
                ->linkToUrl(fn (object $entity) => $this->adjacentEntityUrl($entity, 'prev', $page)));
            $actions->add($page, Action::new(Action::GOTO_NEXT, t('action.goto_next', domain: 'admin'), 'fa-solid fa-fw fa-angle-right')
                ->renderAsTooltip()
                ->linkToUrl(fn (object $entity) => $this->adjacentEntityUrl($entity, 'next', $page)));
        }

        return $actions;
    }

    /**
     * Edit/detail URL of the neighbouring record in the index's default id
     * ordering (id DESC: "next" walks down the list toward older rows) -
     * empty string when there is no neighbour, which the action templates
     * treat as "don't render this action".
     */
    protected function adjacentEntityUrl(object $entity, string $direction, string $page): string
    {
        // The next id up (prev) or down (next), through the finder: on the persistence chosen.
        $neighbour = $this->repositories->of(static::getEntityFqcn())->findOneBy(
            [Group::of(Parser::SEPARATOR_AND, Criterion::of('id', $entity->getId(), 'prev' === $direction ? Parser::OPTION_GREATER : Parser::OPTION_LOWER))],
            ['id' => 'prev' === $direction ? 'ASC' : 'DESC'],
        );
        $neighbourId = null !== $neighbour && method_exists($neighbour, 'getId') ? $neighbour->getId() : null;

        if (null === $neighbourId) {
            return '';
        }

        return $this->adminUrlGenerator
            ->setController(static::class)
            ->setAction(Actions::PAGE_DETAIL === $page ? Action::DETAIL : Action::EDIT)
            ->setEntityId($neighbourId)
            ->generateUrl();
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setDefaultSort(['id' => 'DESC'])
            ->setPaginatorPageSize(20);
    }

    public function configureFilters(\Base\Admin\Filter\Filters $filters): \Base\Admin\Filter\Filters
    {
        return $filters;
    }

    /**
     * A line about THIS record under its heading on the detail and edit
     * pages - what the list cannot say at a glance: a payment method's
     * gateway reachable or not, when an order last moved. Plain text,
     * escaped; null (the default) shows nothing.
     */
    public function configureRecordNote(object $entity): ?string
    {
        return null;
    }

    /**
     * Whether this record may be deleted now - false for one others still
     * rely on (a payment method orders were paid with, a feature products
     * carry). The delete button disappears from every page and the delete
     * routes refuse it, so the rule holds whatever the button shows.
     */
    public function isDeletable(object $entity): bool
    {
        return true;
    }

    // -----------------------------------------------------------------
    // page actions
    // -----------------------------------------------------------------

    public function index(Request $request): Response
    {
        $crud = $this->getCrudConfig(Crud::PAGE_INDEX, Action::INDEX);
        $this->denyAccessUnlessGrantedToRun($crud);

        $fields = $this->getFields(Crud::PAGE_INDEX);

        $sort = $this->getSort($request, $crud);
        $query = trim($request->query->getString('query'));
        $filters = $this->getFiltersConfig();
        $filterValues = $request->query->all('filters');
        $paginator = $this->indexPage($crud, $sort, $query, $filters, $filterValues, max(1, $request->query->getInt('page', 1)));

        $rows = [];
        foreach ($paginator as $entity) {
            $rows[] = [
                'entity' => $entity,
                'fields' => $this->resolveFields($fields, $entity, FieldDescriptor::PAGE_INDEX),
            ];
        }

        $actions = $this->getActionsConfig();

        return $this->renderCrud('@Admin/crud/index.html.twig', [
            'crud' => $crud,
            'fields' => array_map(fn ($f) => $f instanceof FieldInterface ? $f->getAsDto() : $f, is_array($fields) ? $fields : iterator_to_array($fields, false)),
            'rows' => $rows,
            'paginator' => $paginator,
            'actions' => $actions,
            'sort' => $sort,
            'query' => $query,
            'filters' => $filters,
            'filter_values' => $filterValues,
            'new_variants' => $this->getNewVariants(),
        ]);
    }

    /**
     * The concrete creatable classes reachable from this CRUD's "new"
     * button: the entity itself plus any discriminator-map
     * subclass that has its own registered CRUD controller. More than one
     * entry turns the index's create button into a subclass chooser (the
     * historical "action-discriminator" dropdown); a lone entry (the
     * common case, no inheritance) keeps the plain button.
     *
     * @return array<int, array{label: string, url: string}>
     */
    protected function getNewVariants(): array
    {
        $entityFqcn = static::getEntityFqcn();
        $variants = [];
        foreach ($this->shape($entityFqcn)->discriminatorMap() ?: [$entityFqcn] as $class) {
            if ($class !== $entityFqcn && !is_subclass_of($class, $entityFqcn)) {
                continue;
            }
            if ((new \ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $controller = static::getCrudControllerFqcn($class);
            // a kind nothing but this (abstract) list manages cannot be created from here
            if (null === $controller || ($controller === static::class && (new \ReflectionClass(static::getEntityFqcn()))->isAbstract())) {
                continue;
            }
            // nor one whose own CRUD this user may not open
            if ($controller !== static::class && !$this->menuBuilder->isCrudGranted($controller)) {
                continue;
            }

            try {
                $url = $this->adminUrlGenerator->setController($controller)->setAction(Action::NEW)->generateUrl();
            } catch (\InvalidArgumentException) {
                continue; // controller exists but isn't registered (mid-migration)
            }

            $shortName = substr((string) strrchr('\\' . $class, '\\'), 1);
            $variants[$url] = [
                'label' => ucfirst(strtolower(trim(preg_replace('/(?<=[a-z0-9])([A-Z])/', ' $1', $shortName)))),
                'url' => $url,
            ];
        }

        return array_values($variants);
    }

    public function detail(Request $request, string $entityId): Response
    {
        $crud = $this->getCrudConfig(Crud::PAGE_DETAIL, Action::DETAIL);
        $this->denyAccessUnlessGrantedToRun($crud);

        $entity = $this->findEntity($entityId);
        if (null !== $redirect = $this->canonicalIdentifierRedirect($request, $entity, $entityId, Action::DETAIL)) {
            return $redirect;
        }
        $this->adminContext->setEntity($entity);

        return $this->renderCrud('@Admin/crud/detail.html.twig', [
            'crud' => $crud,
            'entity' => $entity,
            'record_note' => $this->configureRecordNote($entity),
            'entityId' => $entityId,
            'fields' => $this->resolveFields($this->getFields(Crud::PAGE_DETAIL), $entity, FieldDescriptor::PAGE_DETAIL),
            'actions' => $this->getActionsConfig(),
        ]);
    }

    public function new(Request $request): Response
    {
        $crud = $this->getCrudConfig(Crud::PAGE_NEW, Action::NEW);
        $this->denyAccessUnlessGrantedToRun($crud);
        $this->denyUnlessEnabled(Action::NEW);

        // An abstract list creates through its concrete kinds: straight to
        // the only one, else nothing to create here (the list's "new" menu
        // names them).
        if ((new \ReflectionClass(static::getEntityFqcn()))->isAbstract()) {
            $variants = $this->getNewVariants();
            if (1 === \count($variants)) {
                return $this->redirect($variants[0]['url']);
            }

            throw $this->createNotFoundException(sprintf('"%s" is abstract: create one of its kinds.', static::getEntityFqcn()));
        }

        $entity = $this->createEntity(static::getEntityFqcn());
        $this->adminContext->setEntity($entity);

        $form = $this->fieldFormBuilder->createForm($entity, $this->getFields(Crud::PAGE_NEW), FieldDescriptor::PAGE_NEW, $crud->getNewFormOptions());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->write('persist', $entity);
            $this->addFlash('success', new \Symfony\Component\Translation\TranslatableMessage('flash.created', [], 'admin'));

            return $this->redirectAfterSubmit($request, $entity);
        }

        return $this->renderCrud('@Admin/crud/new.html.twig', [
            'crud' => $crud,
            'entity' => $entity,
            'form' => $form,
            'actions' => $this->getActionsConfig(),
        ]);
    }

    public function edit(Request $request, string $entityId): Response
    {
        $crud = $this->getCrudConfig(Crud::PAGE_EDIT, Action::EDIT);
        $this->denyAccessUnlessGrantedToRun($crud);
        $this->denyUnlessEnabled(Action::EDIT);

        $entity = $this->findEntity($entityId);
        $this->denyAccessUnlessGrantedOn(Action::EDIT, $entity);
        if (null !== $redirect = $this->canonicalIdentifierRedirect($request, $entity, $entityId, Action::EDIT)) {
            return $redirect;
        }
        $this->adminContext->setEntity($entity);

        $form = $this->fieldFormBuilder->createForm($entity, $this->getFields(Crud::PAGE_EDIT), FieldDescriptor::PAGE_EDIT, $crud->getEditFormOptions());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->write('update', $entity);
            $this->addFlash('success', new \Symfony\Component\Translation\TranslatableMessage('flash.updated', [], 'admin'));

            return $this->redirectAfterSubmit($request, $entity);
        }

        // Refused, the account signed in is read again as it is stored: its session kept the address typed, which is not
        // theirs, and they were signed out. The form keeps what was typed.
        if ($form->isSubmitted() && $entity === $this->getUser()) {
            $this->unitOfWork->refresh($entity);
        }

        return $this->renderCrud('@Admin/crud/edit.html.twig', [
            'crud' => $crud,
            'entity' => $entity,
            'record_note' => $this->configureRecordNote($entity),
            'entityId' => $entityId,
            'form' => $form,
            'actions' => $this->getActionsConfig(),
        ]);
    }

    /**
     * One slice of an embedded collection, rendered on demand.
     *
     * Collections are capped (CollectionType::$max_entries) because every entry
     * is a full sub-form whose relations get hydrated - measured at ~3 queries
     * each, so an unbounded collection is an unbounded query count. The cap
     * bounds the initial page; this renders the rest when the operator actually
     * asks for it.
     *
     * The form is rebuilt with the collection WINDOWED to the requested slice,
     * so this request pays for that slice only. array_slice preserves keys in
     * CollectionType, so a lazily fetched entry keeps its real index and still
     * binds to the right slot when the parent form is submitted.
     */
    public function collectionEntries(Request $request, string $entityId, string $field): Response
    {
        $crud = $this->getCrudConfig(Crud::PAGE_EDIT, Action::EDIT);
        $this->denyAccessUnlessGrantedToRun($crud);
        $this->denyUnlessEnabled(Action::EDIT);

        $entity = $this->findEntity($entityId);
        $this->denyAccessUnlessGrantedOn(Action::EDIT, $entity);
        $offset = max(0, $request->query->getInt('offset'));
        $limit = min(50, max(1, $request->query->getInt('limit', 10)));

        // Work on DESCRIPTORS, not the field objects: getFields() yields
        // FieldInterface instances (IdField, SelectField...), and only their
        // DTO exposes getProperty(). FieldFormBuilder performs the same
        // conversion, and accepts either shape, so passing descriptors through
        // produces byte-identical field names to the full form.
        $fields = [];
        foreach ($this->getFields(Crud::PAGE_EDIT) as $candidate) {
            $fields[] = $candidate instanceof FieldInterface ? $candidate->getAsDto() : $candidate;
        }

        $target = null;
        foreach ($fields as $candidate) {
            if ($candidate->getProperty() === $field) {
                $target = $candidate;
                break;
            }
        }

        if (null === $target) {
            throw $this->createNotFoundException(sprintf('No field "%s" on this CRUD.', $field));
        }

        // Window THIS field only; every other field keeps its normal options so
        // the generated names stay identical to the ones the full form emits.
        $target->setFormTypeOption('entry_offset', $offset);
        $target->setFormTypeOption('max_entries', $limit);

        $form = $this->fieldFormBuilder->createForm($entity, $fields, FieldDescriptor::PAGE_EDIT, $crud->getEditFormOptions());

        $child = $form->get($field);
        if ($child->has('_collection')) {
            $child = $child->get('_collection');
        }

        return $this->render('@Admin/crud/_collection_entries.html.twig', [
            'entries' => $child->createView(),
        ]);
    }

    public function delete(Request $request, string $entityId): Response
    {
        $crud = $this->getCrudConfig(Crud::PAGE_INDEX, Action::DELETE);
        $this->denyAccessUnlessGrantedToRun($crud);
        $this->denyUnlessEnabled(Action::DELETE);

        // same token as the batch form: the row delete button submits it
        if (!$this->isCsrfTokenValid('admin-batch-' . static::getEntityFqcn(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $entity = $this->findEntity($entityId);
        $this->denyAccessUnlessGrantedOn(Action::DELETE, $entity);
        if (!$this->isDeletable($entity)) {
            $this->addFlash('warning', new \Symfony\Component\Translation\TranslatableMessage('flash.not_deletable', [], 'admin'));

            return $this->redirect($this->adminUrlGenerator->setController(static::class)->setAction(Action::INDEX)->generateUrl());
        }
        $this->write('delete', $entity);
        $this->addFlash('success', new \Symfony\Component\Translation\TranslatableMessage('flash.deleted', [], 'admin'));

        return $this->redirect($this->adminUrlGenerator->setController(static::class)->setAction(Action::INDEX)->generateUrl());
    }

    public function batchDelete(Request $request): Response
    {
        $crud = $this->getCrudConfig(Crud::PAGE_INDEX, Action::BATCH_DELETE);
        $this->denyAccessUnlessGrantedToRun($crud);
        $this->denyUnlessEnabled(Action::BATCH_DELETE);

        if (!$this->isCsrfTokenValid('admin-batch-' . static::getEntityFqcn(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        // Removed one by one (each still asked isDeletable(), each still
        // firing its own preRemove), flushed once: a failure midway then
        // deletes none of the selection instead of the records before it.
        $kept = 0;
        $removed = 0;
        foreach ($request->request->all('batchIds') as $entityId) {
            $entity = $this->repositories->of(static::getEntityFqcn())->find($entityId);
            if (null === $entity) {
                continue;
            }
            if (!$this->isDeletable($entity) || !$this->isGrantedOn(Action::BATCH_DELETE, $entity)) {
                ++$kept;
                continue;
            }
            $this->removeRecord($this->unitOfWork, $entity);
            ++$removed;
        }
        if ($removed > 0) {
            $this->unitOfWork->flush();
        }
        if ($kept > 0) {
            $this->addFlash('warning', new \Symfony\Component\Translation\TranslatableMessage('flash.not_deletable', [], 'admin'));
        }

        return $this->redirect($this->adminUrlGenerator->setController(static::class)->setAction(Action::INDEX)->generateUrl());
    }

    /**
     * Backs crud/field/boolean.html.twig's inline switch - the whole reason
     * this exists rather than routing a toggle through the normal edit
     * form. Deliberately narrow: only properties that are ACTUALLY
     * configured as a BooleanField with the switch option on, on THIS
     * crud's own field list, can be flipped - a client can't toggle an
     * arbitrary property just by guessing its name, and this can't be used
     * to touch fields the controller never chose to expose as a switch in
     * the first place. Requires edit permission, same CSRF token family as
     * the rest of this controller's mutations.
     */
    public function toggle(Request $request, string $entityId): Response
    {
        $crud = $this->getCrudConfig(Crud::PAGE_EDIT, Action::EDIT);
        $this->denyAccessUnlessGrantedToRun($crud);
        $this->denyUnlessEnabled(Action::EDIT);

        $payload = $request->toArray();
        $property = (string) ($payload['property'] ?? '');
        $token = (string) ($payload['_token'] ?? '');

        if (!$this->isCsrfTokenValid(\Base\Field\BooleanField::CSRF_TOKEN_NAME, $token)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $togglable = null;
        foreach ($this->getFields(Crud::PAGE_INDEX) as $field) {
            $descriptor = $field->getAsDto();
            if ($descriptor->getProperty() === $property
                && $field instanceof \Base\Field\BooleanField
                && $descriptor->getCustomOption(\Base\Field\BooleanField::OPTION_RENDER_AS_SWITCH)
            ) {
                $togglable = $descriptor;
                break;
            }
        }
        if (null === $togglable) {
            throw $this->createNotFoundException(sprintf('"%s" is not a switchable field on this crud.', $property));
        }

        $entity = $this->findEntity($entityId);
        $this->denyAccessUnlessGrantedOn(Action::EDIT, $entity);
        $accessor = \Symfony\Component\PropertyAccess\PropertyAccess::createPropertyAccessor();
        $newValue = !$accessor->getValue($entity, $property);
        $accessor->setValue($entity, $property, $newValue);
        $this->write('update', $entity);

        return $this->json(['property' => $property, 'value' => $newValue]);
    }

    // -----------------------------------------------------------------
    // overridable persistence + query hooks
    // -----------------------------------------------------------------

    /**
     * Constructor parameter names that mean "who this record belongs to".
     *
     * Matching on the NAME rather than the User type is deliberate and
     * load-bearing. Plenty of constructors here take a User that is not an
     * owner at all - Sanction's is `(?User $user, ?Penalty $penalty, ?User
     * $moderator, ...)`, where the first User is the person being
     * sanctioned - so filling every User parameter with whoever is logged
     * in would quietly sanction the moderator instead of the offender.
     */
    private const OWNER_PARAMETERS = ['owner', 'author'];

    public function createEntity(string $entityFqcn): object
    {
        $reflection = new \ReflectionClass($entityFqcn);
        $constructor = $reflection->getConstructor();

        if (null === $constructor) {
            return new $entityFqcn();
        }

        // A new record defaults to being owned by whoever is creating it -
        // which is what makes a new article arrive with its author already
        // filled in, rather than requiring the one person who cannot be
        // wrong about it to pick themselves from a list every time. It stays
        // an ordinary pre-filled form value: the field is still editable, so
        // publishing on someone else's behalf costs one change instead of
        // being the default state.
        //
        // Passed through the CONSTRUCTOR rather than set afterwards because
        // each entity decides for itself what owning it means. Article and
        // Destination expose the field as `authors`, a property that Alias
        // only binds to `owners` on prePersist/postLoad - so on a brand-new
        // in-memory instance the two collections are still separate, and
        // calling addOwner() afterwards would fill the one the form is not
        // reading. Their constructors seed both; only they know that.
        $owner = $this->getUser();
        $parameters = $constructor->getParameters();
        $ownerIndex = null !== $owner ? $this->resolveOwnerParameter($entityFqcn, $parameters) : null;

        // The owner is not always the first parameter - Photo's signature is
        // `(?string $image, ?User $owner, ...)` - so optional parameters
        // before it are filled with their own declared defaults instead of
        // stopping the walk, then any purely-default tail is trimmed back
        // off so entities without an owner are constructed exactly as before.
        $arguments = [];
        $lastMeaningful = -1;

        foreach ($parameters as $index => $parameter) {
            if ($index === $ownerIndex) {
                $arguments[$index] = $owner;
                $lastMeaningful = $index;

                continue;
            }

            // A variadic tail accepts no positional default, so anything
            // past here would be inventing arguments the signature never
            // asked for. (Gallery's `(...$args)` forwards straight to
            // Thread's constructor, which is why it can still be the owner
            // slot above.)
            if ($parameter->isVariadic()) {
                break;
            }

            if ($parameter->isOptional()) {
                if (!$parameter->isDefaultValueAvailable()) {
                    break;
                }

                $arguments[$index] = $parameter->getDefaultValue();

                continue;
            }

            $type = $parameter->getType();

            // required constructor args (pathed settings, ...): pass null/''
            // defaults so the blank instance is form-fillable; override
            // createEntity() when the entity needs a smarter default
            $arguments[$index] = ($type instanceof \ReflectionNamedType && 'string' === $type->getName() && !$type->allowsNull()) ? '' : null;
            $lastMeaningful = $index;
        }

        $arguments = \array_slice($arguments, 0, $lastMeaningful + 1);
        $entity = [] === $arguments ? new $entityFqcn() : $reflection->newInstanceArgs($arguments);

        if (null !== $ownerIndex) {
            $this->bindOwnerAliases($reflection, $entity);
        }

        return $entity;
    }

    /**
     * The property Thread keeps its owners in, and the one an #[Alias] has to
     * name to be an alias OF ownership rather than of something else.
     */
    private const OWNERS_PROPERTY = 'owners';

    /**
     * Point aliased owner properties at the owners collection.
     *
     * Five entities expose their owners under a second name via #[Alias] -
     * Article, Destination, Comment, Gallery and Calendar all call it
     * `authors` - and that is the name their CRUD form actually binds to. But
     * Alias only ties the two properties together on postLoad/prePersist, so
     * on an instance that has just been constructed and not yet saved they
     * are still two separate values: the constructor filled `owners`, and the
     * form reads an `authors` that is still null. The author field came up
     * blank on four of the five for exactly that reason.
     *
     * Article is the one that worked, because its constructor happens to seed
     * `authors` by hand as well. Doing this here instead means the other four
     * do not each need to remember to - and the entity that already does is
     * unharmed, since Alias::bind() unions the two collections by key rather
     * than appending, so the owner does not end up listed twice.
     *
     * Restricted to aliases OF `owners`: the same attribute is also used for
     * unrelated things (Gallery's `photos` aliases `children`), and binding
     * those early is a broader change than defaulting an author calls for.
     */
    private function bindOwnerAliases(\ReflectionClass $reflection, object $entity): void
    {
        foreach ($reflection->getProperties() as $property) {
            foreach ($property->getAttributes(Alias::class) as $attribute) {
                $alias = $attribute->newInstance();

                if (self::OWNERS_PROPERTY !== $alias->column) {
                    continue;
                }

                $alias->bind($entity, $alias->column, $property->getName());
            }
        }
    }

    /**
     * Which constructor argument, if any, should receive the current user.
     *
     * Two rules, in this order:
     *
     * 1. A parameter explicitly named owner/author, whatever its position.
     *    This has to win outright, because Photo is a Thread whose first
     *    parameter is its image and whose owner is second - positional
     *    guessing there would set the filename to a User.
     *
     * 2. Failing that, the FIRST parameter of a Thread subclass. Every
     *    thread in this codebase takes its owner first and forwards it to
     *    Thread::__construct(), but they do not agree on how to spell it:
     *    Destination declares an untyped `$user`, and Gallery declares
     *    `(...$args)` and forwards the lot. Neither is name- or
     *    type-matchable, and both mean the same thing. Restricting the
     *    positional rule to Thread subclasses is what keeps it safe -
     *    Sanction and Notification also lead with a User that is emphatically
     *    not their owner, and neither is a Thread.
     *
     * @param list<\ReflectionParameter> $parameters
     */
    private function resolveOwnerParameter(string $entityFqcn, array $parameters): ?int
    {
        foreach ($parameters as $index => $parameter) {
            if (\in_array(\strtolower($parameter->getName()), self::OWNER_PARAMETERS, true)) {
                return $this->acceptsOwner($parameter) ? $index : null;
            }
        }

        if ([] === $parameters || !\is_subclass_of($entityFqcn, \Base\Entity\Thread::class)) {
            return null;
        }

        return $this->acceptsOwner($parameters[0]) ? 0 : null;
    }

    /**
     * Whether the logged-in user can actually be passed here - an untyped or
     * variadic parameter takes anything, a typed one has to agree.
     */
    private function acceptsOwner(\ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        if (null === $type || $parameter->isVariadic()) {
            return true;
        }

        return $type instanceof \ReflectionNamedType
            && !$type->isBuiltin()
            && $this->getUser() instanceof ($type->getName());
    }

    /*
     * The write hooks: persistRecord(), updateRecord(), deleteRecord() and removeRecord() write through the persistence
     * the site chose (omnisense/omnibridge's UnitOfWork); new, edit, the inline switch, delete and the batch delete call
     * them. Override them to change how a record is written, on every persistence.
     */

    public function persistRecord(UnitOfWork $unitOfWork, object $entity): void
    {
        $unitOfWork->persist($entity);
        $unitOfWork->flush();
    }

    public function updateRecord(UnitOfWork $unitOfWork, object $entity): void
    {
        $unitOfWork->flush();
    }

    public function deleteRecord(UnitOfWork $unitOfWork, object $entity): void
    {
        $this->removeRecord($unitOfWork, $entity);
        $unitOfWork->flush();
    }

    /**
     * deleteRecord() without its flush - batchDelete() removes each record
     * through here and flushes the lot once. Override this one, not
     * deleteRecord(), to change how a record goes: both paths run it.
     */
    public function removeRecord(UnitOfWork $unitOfWork, object $entity): void
    {
        $unitOfWork->remove($entity);
    }

    /** A write of the actions, through its hook (persist, update, delete). */
    private function write(string $hook, object $entity): void
    {
        // The roles are the super-administrator's to give: a CRUD opened to administrators gives none they do not hold.
        if (\in_array($hook, ['persist', 'update'], true) && $this->holdsMore($entity) && !$this->isGranted(UserRole::SUPERADMIN)) {
            // Read again as it is stored: nothing written later in the request takes the refused roles along.
            'update' === $hook && $this->unitOfWork->refresh($entity);

            throw $this->createAccessDeniedException('An account or a group is given no role above those of the account signed in.');
        }

        $this->{$hook.'Record'}($this->unitOfWork, $entity);
    }

    /**
     * The list's page: its search and its filters as criteria of the core's finder language (indexCriteria()), its
     * order, its page, through omnibase's Paginator on the repository of the persistence the site chose.
     *
     * @param array<string, string> $sort
     */
    protected function indexPage(Crud $crud, array $sort, string $query, \Base\Admin\Filter\Filters $filters, array $filterValues, int $page): Pagination
    {
        return $this->paginator->paginate(
            $this->repositories->of(static::getEntityFqcn()),
            $this->indexCriteria($crud, $query, $filters, $filterValues),
            [] === $sort ? null : $sort,
            $page,
            $crud->getPaginatorPageSize(),
        );
    }

    /**
     * The list's conditions in the core's finder language: the search, an OR group of the text fields
     * containing the words whatever their case, and each active filter's group (Filter::match()), all ANDed.
     * Override it to narrow a list on every persistence (add a criterion, a Group::of()...).
     *
     * @return list<Group>
     */
    protected function indexCriteria(Crud $crud, string $query, \Base\Admin\Filter\Filters $filters, array $filterValues): array
    {
        $criteria = [];
        if ('' !== $query && null !== $search = $this->searchCriterion($crud, $query)) {
            $criteria[] = $search;
        }
        foreach ($filters->getAll() as $property => $filter) {
            $value = $filterValues[$property] ?? null;
            if (\Base\Admin\Filter\Filter::isActive($value) && null !== $match = $filter->match($value)) {
                $criteria[] = $match;
            }
        }

        return $criteria;
    }

    /** The search: LOWER(field) LIKE '%words%' over the search fields, ORed; null when there is none. */
    protected function searchCriterion(Crud $crud, string $query): ?Group
    {
        $pattern = '%'.mb_strtolower($query).'%';
        $members = array_map(static fn (string $property) => Criterion::of($property, $pattern, Parser::OPTION_INSENSITIVE, Parser::OPTION_PARTIAL), $this->searchFields($crud));

        return [] === $members ? null : Group::of(Parser::SEPARATOR_OR, ...$members);
    }

    /**
     * The crud's searchFields; every string-ish field shown on the index when none are declared.
     *
     * @return list<string>
     */
    protected function searchFields(Crud $crud): array
    {
        $searchFields = $crud->getSearchFields();
        if ([] === $searchFields) {
            $shape = $this->shape(static::getEntityFqcn());
            foreach ($this->getFields(Crud::PAGE_INDEX) as $field) {
                $property = $field->getAsDto()->getProperty();
                if ($shape->hasField($property) && \in_array($shape->fieldType($property), ['string', 'text'], true)) {
                    $searchFields[] = $property;
                }
            }
        }

        return array_values($searchFields);
    }

    protected function getFiltersConfig(): \Base\Admin\Filter\Filters
    {
        $filters = $this->configureFilters(\Base\Admin\Filter\Filters::new());

        // Every Thread carries a state, and nothing declared a filter for it -
        // so a Counter widget reading "7 brouillons" had nowhere to send you
        // that actually showed those 7. Offered by default rather than added
        // to each CRUD by hand, and only when that CRUD has not named `state`
        // itself, so an explicit declaration still wins.
        $entityFqcn = static::getEntityFqcn();
        if (null === $filters->get('state') && \is_subclass_of($entityFqcn, \Base\Entity\Thread::class)) {
            // value => label, as every choice filter: the labels are the core's enum words, in
            // the reader's language, and "State" the forms domain's.
            $filters->add(\Base\Admin\Filter\Filter::new('state', 'State')->asChoice([
                \Base\Enum\ThreadState::PUBLISH => '@enums.thread_state.state_publish._singular',
                \Base\Enum\ThreadState::DRAFT => '@enums.thread_state.state_draft._singular',
                \Base\Enum\ThreadState::FUTURE => '@enums.thread_state.state_future._singular',
                \Base\Enum\ThreadState::SECRET => '@enums.thread_state.state_publish_secret._singular',
                \Base\Enum\ThreadState::ARCHIVE => '@enums.thread_state.state_publish_archive._singular',
            ]));
        }

        // guess widget types from the entity's shape (its fields' column types) for plain add('property')
        $shape = $this->shape(static::getEntityFqcn());
        foreach ($filters->getAll() as $property => $filter) {
            if (\Base\Admin\Filter\Filter::TYPE_TEXT === $filter->getType() && $shape->hasField($property)) {
                static::guessFilterType($filter, (string) $shape->fieldType($property));
            }
            // the days asked are those the list shows
            if (MomentZone::isMoment($shape, $filter->getProperty())) {
                $filter->setDayZone(MomentZone::current());
            }
        }

        return $filters;
    }

    /**
     * A filter added by its property alone, by the field's type in the entity's shape: boolean, numeric,
     * or a date range for every moment - the dates and the core's utc_datetime(_immutable).
     */
    protected static function guessFilterType(\Base\Admin\Filter\Filter $filter, string $fieldType): void
    {
        match ($fieldType) {
            'boolean' => $filter->asBoolean(),
            'integer', 'smallint', 'bigint', 'float', 'decimal' => $filter->asNumeric(),
            'date', 'date_immutable', 'datetime', 'datetime_immutable', 'datetimetz', 'datetimetz_immutable',
            'utc_datetime', 'utc_datetime_immutable' => $filter->asDate(),
            default => null,
        };
    }

    // -----------------------------------------------------------------
    // plumbing
    // -----------------------------------------------------------------

    protected function getCrudConfig(string $pageName, string $actionName): Crud
    {
        $crud = $this->translateCrudLabels($this->buildCrudConfig($pageName, $actionName));

        $this->adminContext
            ->setCrudControllerFqcn(static::class)
            ->setCrud($crud);

        return $crud;
    }

    /**
     * The words of the page's config: a label, a page title or a help given
     * as a translation key that names its domain ('@agenda.admin.event.plural')
     * or as a TranslatableInterface is translated here, once, for every
     * template that prints it - the list's title printed the key itself.
     * Plain words ('Journaux') are left as they are.
     */
    protected function translateCrudLabels(Crud $crud): Crud
    {
        $words = function (mixed $label): mixed {
            if (null === $this->labelTranslator) {
                return $label;
            }
            if ($label instanceof TranslatableInterface) {
                return $label->trans($this->labelTranslator);
            }
            if (\is_string($label) && str_starts_with($label, '@')) {
                $translated = $this->labelTranslator->trans($label);

                return '' !== $translated ? $translated : $label;
            }

            return $label;
        };

        $crud->setEntityLabelInSingular($words($crud->getEntityLabelInSingular()));
        $crud->setEntityLabelInPlural($words($crud->getEntityLabelInPlural()));
        foreach ([Crud::PAGE_INDEX, Crud::PAGE_DETAIL, Crud::PAGE_NEW, Crud::PAGE_EDIT] as $page) {
            if (null !== $title = $crud->getPageTitle($page)) {
                $crud->setPageTitle($page, $words($title));
            }
            if (null !== $help = $crud->getHelp($page)) {
                $crud->setHelp($page, $words($help));
            }
        }

        return $crud;
    }

    /**
     * configureCrud()'s result, without making it the page's config - what
     * getCrudConfig() fills the AdminContext with, and what the screens
     * linking here read without running a request through this controller.
     */
    protected function buildCrudConfig(string $pageName, string $actionName): Crud
    {
        return $this->configureCrud(
            Crud::new()
                ->setEntityFqcn(static::getEntityFqcn())
                ->setCurrentPage($pageName)
                ->setCurrentAction($actionName)
        );
    }

    /**
     * The entity permission configureCrud() declares
     * (Crud::setEntityPermission()), read for the index - the page a menu
     * item or a quick access card opens. The menu, the dashboard and the
     * links to related records ask it through CrudAccessChecker to hide
     * what denyAccessUnlessGrantedToRun() would refuse; the AdminContext
     * is left alone.
     */
    public function getEntityPermission(): ?string
    {
        return $this->buildCrudConfig(Crud::PAGE_INDEX, Action::INDEX)->getEntityPermission();
    }

    protected ?Actions $actionsConfig = null;

    /** @var array<string, ?string> action or crud action name => permission its Action declares */
    protected array $actionPermissions = [];

    protected function getActionsConfig(): Actions
    {
        if (null !== $this->actionsConfig) {
            return $this->actionsConfig;
        }

        $actions = $this->configureActions(Actions::new());

        // #[OpenToAdmins] on the CRUD: the actions that write are the site's
        // administrators', where configureActions() set no permission itself.
        if (null !== $open = OpenToAdmins::of(static::class)) {
            $actions->openTo($open->role, ...$open->actions);
        }

        // isDeletable() hides every delete button, on top of whatever
        // display condition the CRUD gave it; isAbove() that one and the
        // edit button.
        foreach ([Actions::PAGE_INDEX, Actions::PAGE_DETAIL, Actions::PAGE_EDIT] as $pageName) {
            foreach ([Action::EDIT, Action::DELETE] as $actionName) {
                $action = $actions->getAll($pageName)[$actionName] ?? null;
                if (null !== $action) {
                    $shown = $action->getDisplayCallable();
                    $action->displayIf(fn (mixed $entity) => !\is_object($entity) || ((Action::DELETE !== $actionName || $this->isDeletable($entity)) && !$this->isAbove($entity) && (null === $shown || $shown($entity))));
                }
            }
        }

        foreach ([Actions::PAGE_INDEX, Actions::PAGE_DETAIL, Actions::PAGE_EDIT, Actions::PAGE_NEW] as $pageName) {
            foreach ($actions->getAll($pageName) as $actionName => $action) {
                $permission = $actions->getEffectivePermission($actionName, $action);

                // kept before an ungranted action is dropped below: the
                // gate of a #[CrudAction] reads it (see guardAdminAction())
                // and the action it guards may be one this user never sees
                $this->actionPermissions[$actionName] ??= $permission;
                if (null !== ($crudActionName = $action->getCrudActionName())) {
                    $this->actionPermissions[$crudActionName] ??= $permission;
                }

                if (null !== $permission && !$this->isGranted($permission)) {
                    $actions->remove($pageName, $actionName);
                } elseif (null !== $permission && $action->isEntityAction()) {
                    // Granted in general, maybe not on every record (a
                    // shop's owner, their own shop's products): each row
                    // asks about its own - see denyAccessUnlessGrantedOn().
                    $shown = $action->getDisplayCallable();
                    $action->displayIf(fn (mixed $entity) => !\is_object($entity) || ($this->isGranted($permission, $entity) && (null === $shown || $shown($entity))));
                }
            }
        }

        $this->adminContext->setActions($actions);

        return $this->actionsConfig = $actions;
    }

    /**
     * @return iterable<FieldInterface>
     */
    protected function getFields(string $pageName): iterable
    {
        $fields = $this->configureFields($pageName);

        return is_array($fields) ? $fields : iterator_to_array($fields, false);
    }

    protected function getSort(Request $request, Crud $crud): array
    {
        $sort = $request->query->all('sort');
        if ([] === $sort) {
            return $crud->getDefaultSort();
        }

        // A field, or a path one association deep (author.username): what every persistence orders on.
        $clean = [];
        foreach ($sort as $property => $direction) {
            if (preg_match('/^[a-zA-Z0-9_]+(\.[a-zA-Z0-9_]+)?$/', (string) $property)) {
                $clean[$property] = 'DESC' === strtoupper((string) $direction) ? 'DESC' : 'ASC';
            }
        }

        return $clean;
    }

    /**
     * Resolves the {entityId} route parameter, which may be a SLUG, a UUID
     * or the numeric id - URLs are generated with the first of those the
     * entity has (see FieldValueResolver::entityIdentifier), but all three
     * keep working so older links and bookmarks never break.
     *
     * A purely numeric value is tried as the primary key FIRST: that is the
     * overwhelmingly common case and skips two pointless queries. Anything
     * else goes to the slug/uuid lookups, and only those fields that
     * actually exist in the entity's shape are queried - asking
     * for a missing field would throw rather than simply miss.
     */
    /**
     * Redirects a record reached by a NON-canonical identifier (typically the
     * numeric id) to its canonical one (the slug) so the readable URL is what
     * ends up in the address bar and in bookmarks.
     *
     * GET only, and never for a submitted form: redirecting a POST would
     * discard the request body, i.e. silently throw away the user's edits.
     * 302 rather than 301 - a slug is editable, so a permanent redirect the
     * browser caches would outlive the mapping it describes.
     *
     * The comparison is CASE-INSENSITIVE: identifier lookups run through the
     * database's collation, which for this app is case-insensitive, so
     * "/admin/users/alice" and "/admin/users/Alice" already load the same
     * record. Bouncing one to the other would be a redirect that changes
     * nothing a reader can act on. A difference in anything OTHER than case
     * (a stale slug, an id, an accent the collation folded) still redirects.
     */
    protected function canonicalIdentifierRedirect(Request $request, object $entity, string $entityId, string $action): ?Response
    {
        if (!$request->isMethod('GET')) {
            return null;
        }

        $canonical = (string) $this->fieldValueResolver->entityIdentifier($entity);
        if ('' === $canonical || mb_strtolower($canonical) === mb_strtolower($entityId)) {
            return null;
        }

        return $this->redirect(
            $this->adminUrlGenerator->setController(static::class)->setAction($action)->setEntityId($canonical)->generateUrl()
        );
    }

    protected function findEntity(string $entityId): object
    {
        $fqcn = static::getEntityFqcn();
        $entity = null;

        if (ctype_digit($entityId)) {
            $entity = $this->repositories->of($fqcn)->find($entityId);
        }

        if (null === $entity) {
            // The CRUD's own class first, then its mapped subclasses: an
            // application entity extending a bundle one (App\Entity\User\Group
            // on Base\Entity\User\Group) may add the slug the parent lacks,
            // and entityIdentifier() builds the URL from the loaded object -
            // the subclass - so the lookup must reach the subclass's fields.
            $classes = [$fqcn, ...$this->shape($fqcn)->entity->subclasses];
            foreach ($classes as $class) {
                $shape = $this->shape($class);
                $repository = $this->repositories->of($class);

                // Asks the resolver rather than holding its own list, so what we
                // RESOLVE always covers what entityIdentifier() GENERATES under
                // the current admin.url_identifier config - and then some: this
                // list is deliberately the WIDER one, so narrowing the config
                // shortens new URLs without 404ing links already in the wild.
                foreach ($this->fieldValueResolver->resolvableIdentifierFieldsFor($class) as $field) {
                    if (!$shape->hasField($field)) {
                        continue;
                    }

                    $entity = $repository->findOneBy([$field => $entityId]);
                    if (null !== $entity) {
                        break 2;
                    }
                }
            }
        }

        // Last resort: a non-numeric primary key (a string id) still
        // resolves, and so does a numeric one whose row was missed above.
        $entity ??= $this->repositories->of($fqcn)->find($entityId);

        if (null === $entity) {
            throw $this->createNotFoundException(sprintf('No "%s" found for identifier "%s".', $fqcn, $entityId));
        }

        return $entity;
    }

    /**
     * A disabled action (Actions::disable()) is closed, not only hidden: its
     * route answers 404 rather than running on a URL typed by hand.
     */
    protected function denyUnlessEnabled(string $actionName): void
    {
        if ($this->getActionsConfig()->isDisabled(Actions::PAGE_INDEX, $actionName)) {
            throw $this->createNotFoundException(sprintf('"%s" is disabled for "%s".', $actionName, static::getEntityFqcn()));
        }
    }

    /**
     * An action's permission asked again about the record itself, once it is
     * loaded (edit, delete, toggle): a voter given the record as its subject
     * may grant a user some records only - a shop's owner their own shop's
     * products. Without a voter looking at the subject, the answer is the
     * one denyAccessUnlessGrantedToRun() already had.
     */
    protected function denyAccessUnlessGrantedOn(string $actionName, object $entity): void
    {
        if (!$this->isGrantedOn($actionName, $entity)) {
            throw $this->createAccessDeniedException(sprintf('"%s" on this record requires "%s".', $actionName, $this->getActionsConfig()->getEffectivePermission($actionName)));
        }
    }

    protected function isGrantedOn(string $actionName, object $entity): bool
    {
        $permission = $this->getActionsConfig()->getEffectivePermission($actionName);

        return (null === $permission || $this->isGranted($permission, $entity)) && !$this->isAbove($entity);
    }

    /**
     * An account above the one signed in - it holds a role they do not, the hierarchy's and its groups' included - is
     * neither edited nor deleted: whoever edits an account gives it an e-mail and a password, and signs in to it. The
     * rule of the profile's editor (omnibase's Base\Auth\Account\ProfileAccess), here whatever the CRUD opens to
     * whom (#[OpenToAdmins]). A role a site keeps beside the hierarchy is not above a super-administrator, nor is a
     * group: the roles are theirs to give.
     */
    private function isAbove(object $entity): bool
    {
        if ($entity === $this->getUser() || !$this->holdsMore($entity)) {
            return false;
        }

        return !$this->isGranted(UserRole::SUPERADMIN)
            || ($entity instanceof User && \in_array(UserRole::SUPERADMIN, $this->reach(self::rolesOf($entity)), true));
    }

    /** Does this account, or this group, hold a role the account signed in does not? */
    private function holdsMore(object $entity): bool
    {
        if (!$entity instanceof User && !$entity instanceof UserGroup) {
            return false;
        }
        // The roles they signed in with, not those of the record: it may be their own, being edited.
        $held = $this->container->get('security.token_storage')->getToken()?->getRoleNames() ?? [];

        // ROLE_USER is everybody's, a hierarchy may not say it.
        return [] !== array_diff($this->reach(self::rolesOf($entity)), $this->reach($held), [UserRole::USER]);
    }

    /**
     * The roles as the record holds them now. An account keeps its first answer, given before the form was filled, and a
     * picker changes its groups in place: those of the groups are read again.
     *
     * @return array<string>
     */
    private static function rolesOf(User|UserGroup $entity): array
    {
        $roles = $entity->getRoles();
        foreach ($entity instanceof User ? $entity->getGroups() : [] as $group) {
            $roles = array_merge($roles, $group->getRoles());
        }

        return $roles;
    }

    /**
     * @param array<string> $roles
     *
     * @return list<string>
     */
    private function reach(array $roles): array
    {
        $roles = array_values($roles);

        return $this->container->has(Roles::class) ? $this->container->get(Roles::class)->reachable($roles) : $roles;
    }

    protected function denyAccessUnlessGrantedToRun(Crud $crud): void
    {
        $entityPermission = $crud->getEntityPermission();
        if (null !== $entityPermission && !$this->isGranted($entityPermission)) {
            throw $this->createAccessDeniedException(sprintf('Access to "%s" requires "%s".', static::getEntityFqcn(), $entityPermission));
        }

        $actionName = $crud->getCurrentAction();
        $permission = null !== $actionName ? $this->getActionsConfig()->getEffectivePermission($actionName) : null;
        if (null !== $permission && !$this->isGranted($permission)) {
            throw $this->createAccessDeniedException(sprintf('"%s" requires "%s".', $actionName, $permission));
        }
    }

    /**
     * The gate of an action of this CRUD's own (#[CrudAction]: a class of its
     * own, or one of this CRUD's methods), run by AdminActionSubscriber
     * before the action itself: the same entity permission and action
     * permission as every built-in action (denyAccessUnlessGrantedToRun()),
     * plus the permission its Action declares in configureActions() -
     * Action::setPermission() or Actions::setPermission($name, ...) - a
     * 404 when Actions::disable() closed it, and the CSRF token of a
     * writing request (isAdminActionTokenValid()) unless the attribute
     * says csrf: false.
     *
     * @internal public for AdminActionSubscriber only
     */
    public function guardAdminAction(string $name, CrudAction $crudAction, Request $request): void
    {
        $crud = $this->getCrudConfig($crudAction->isEntityAction() ? Crud::PAGE_DETAIL : Crud::PAGE_INDEX, $name);
        $this->denyAccessUnlessGrantedToRun($crud);
        $this->denyUnlessEnabled($name);

        $permission = $this->actionPermissions[$name] ?? null;
        if (null !== $permission && !$this->isGranted($permission)) {
            throw $this->createAccessDeniedException(sprintf('"%s" requires "%s".', $name, $permission));
        }

        if ($crudAction->csrf && !$request->isMethodSafe() && !$this->isAdminActionTokenValid($request, $name)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    /**
     * The token an action's form posts (CrudAction::tokenId(), as `_token`,
     * or an X-CSRF-Token header for a script) - already checked before the
     * action runs, unless the attribute says csrf: false and leaves it to
     * the action:
     *
     *     if (!$this->isAdminActionTokenValid($request, __FUNCTION__)) { throw $this->createAccessDeniedException(); }
     */
    protected function isAdminActionTokenValid(Request $request, string $name): bool
    {
        $token = $request->request->getString('_token') ?: (string) $request->headers->get('X-CSRF-Token', '');

        return $this->isCsrfTokenValid(CrudAction::tokenId($name), $token);
    }

    // -----------------------------------------------------------------
    // what a class action (AbstractCrudAction) asks of its CRUD
    // -----------------------------------------------------------------

    /** @internal for AbstractCrudAction: this CRUD's findEntity() */
    public function crudActionFindEntity(string $entityId): object
    {
        return $this->findEntity($entityId);
    }

    /**
     * @internal for AbstractCrudAction: this CRUD's renderCrud()
     *
     * @param array<string, mixed> $parameters
     */
    public function crudActionRender(string $template, array $parameters): Response
    {
        return $this->renderCrud($template, $parameters);
    }

    /**
     * @internal for AbstractCrudAction: the URL of one of this CRUD's actions, on a record
     *           (its id or the record itself, linked by its readable identifier) or not
     *
     * @param array<string, mixed> $parameters
     */
    public function crudActionUrl(string $action = Action::INDEX, string|int|object|null $entity = null, array $parameters = []): string
    {
        $url = $this->adminUrlGenerator->setController(static::class)->setAction($action);
        if (null !== $entity) {
            $url = $url->setEntityId(\is_object($entity) ? $this->fieldValueResolver->entityIdentifier($entity) : $entity);
        }
        foreach ($parameters as $name => $value) {
            $url = $url->set($name, $value);
        }

        return $url->generateUrl();
    }

    /** @internal for AbstractCrudAction */
    public function crudActionUnitOfWork(): UnitOfWork
    {
        return $this->unitOfWork;
    }

    /** @internal for AbstractCrudAction */
    public function crudActionRepositories(): Repositories
    {
        return $this->repositories;
    }

    /** @internal for AbstractCrudAction */
    public function crudActionContext(): AdminContext
    {
        return $this->adminContext;
    }

    /**
     * Back to this CRUD's list - the usual end of a #[CrudAction], after
     * its flash:
     *
     *     $this->addFlash('success', new TranslatableMessage('flash.rates_refreshed', [], 'admin'));
     *
     *     return $this->redirectToIndex();
     *
     * A record's action can go back to the record instead:
     * $this->redirect($this->adminUrlGenerator->setController(static::class)->setAction(Action::DETAIL)->setEntityId($entityId)->generateUrl()).
     */
    protected function redirectToIndex(): Response
    {
        return $this->redirect($this->adminUrlGenerator->setController(static::class)->setAction(Action::INDEX)->generateUrl());
    }

    protected function redirectAfterSubmit(Request $request, object $entity): Response
    {
        $submitAction = $request->request->getString('submit_action', Action::SAVE_AND_RETURN);
        $url = $this->adminUrlGenerator->setController(static::class);

        // Same slug/uuid-first identifier the rest of the admin links
        // with, so "save and continue" lands on the readable URL.
        $id = $this->fieldValueResolver->entityIdentifier($entity);

        return $this->redirect(match ($submitAction) {
            Action::SAVE_AND_CONTINUE => $url->setAction(Action::EDIT)->setEntityId($id)->generateUrl(),
            Action::SAVE_AND_ADD_ANOTHER => $url->setAction(Action::NEW)->generateUrl(),
            default => $url->setAction(Action::INDEX)->generateUrl(),
        });
    }

    /**
     * The superadmin-customizable title/description for THIS CRUD page.
     *
     * Keyed by the CRUD's URL slug (LayoutScope::CRUD), not by a sidebar
     * menu item: the sidebar-backed customization the system pages use is
     * unreachable here because most CRUD pages have no menu entry at all,
     * so nothing is ever marked selected and the editable header never
     * renders. The slug is stable, unique per CRUD, and already the
     * identity the router uses.
     *
     * Returns the stored item plus the key, so a template can render an
     * editable header even when nothing has been customized yet (the key
     * is what the in-place editor posts back).
     */
    protected function crudPageCustomization(): array
    {
        // The lookup itself is shared with the system pages (settings, API
        // keys), which hang the very same customization off a "system/<page>"
        // key instead of a CRUD slug - see PageCustomization. Only the naming
        // is local: the CRUD templates have always read crud_* variables.
        $customization = $this->pageCustomization->resolve($this->routeRegistry->getSlug(static::class));

        return [
            'crud_page_key' => $customization['page_key'],
            'crud_page' => $customization['page'],
            'crud_action_order' => $customization['action_order'],
            'crud_action_icons' => $customization['action_icons'],
            'crud_action_hidden' => $customization['action_hidden'],
        ];
    }

    protected function renderCrud(string $template, array $parameters): Response
    {
        if ([] === $this->adminContext->getMainMenu()) {
            $this->adminContext->setMainMenu($this->menuBuilder->buildDefault());
        }
        if ([] === $this->adminContext->getUserMenu()) {
            $this->adminContext->setUserMenu($this->menuBuilder->buildUserMenuDefault($this->getUser()));
        }

        return $this->render($template, $parameters + [
            'admin_context' => $this->adminContext,
            'controller_fqcn' => static::class,
            'customize_enabled' => $this->isGranted(\Base\Enum\UserRole::SUPERADMIN),
        ] + $this->crudPageCustomization());
    }
}
