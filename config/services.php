<?php

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Base\Admin\Context\AdminContext;
use Base\Field\FieldValueResolver;
use Base\Admin\Form\FieldFormBuilder;
use Base\Admin\Controller\AnalyticsController;
use Base\Admin\Controller\LayoutController;
use Base\Admin\Layout\LayoutArranger;
use Base\Admin\Layout\LayoutStore;
use Base\Admin\Router\AdminRouteLoader;
use Base\Admin\Router\AdminRouteRegistry;
use Base\Admin\Router\AdminUrlGenerator;
use Base\Admin\Security\SecurityVoter;
use Base\Admin\Widget\DashboardWidgetTypeRegistry;

/*
 * This file is part of the Glitchr package.
 *
 * (c) Marco Meyer <marco.meyer@glitchr.io>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

return function (ContainerConfigurator $configurator) {

    $services = $configurator->services();
    $services->defaults()
        ->autowire(false)
        ->autoconfigure(false)
        ->public(false);

    $services->set(AdminContext::class);

    // All three declared explicitly (rather than relying on constructor
    // defaults) so AdminExtension can override the last two by NAME from
    // admin.url_identifier config: named arguments only resolve cleanly
    // when no earlier positional slot is left as a gap.
    $services->set(FieldValueResolver::class)
        ->arg('$accessor', null)
        ->arg('$identifierFields', null)
        ->arg('$identifierFieldsByEntity', [])
        ->arg('$lowercaseIdentifiers', false)
        // the entities' shapes of the persistence chosen say which identifier fields are columns (isStoredField())
        ->arg('$shapes', inline_service(\Base\Database\Mapping\EntityShapes::class)
            ->factory([\Base\Database\UnitOfWorks::class, 'shapes'])
            ->args([service(\Base\Contract\UnitOfWork::class)]));

    // the unit of work: an AssociationField is found by the association's target class (the entity's shape on the
    // persistence chosen) and built as a picker (FieldFormBuilder::addField()).
    $services->set(FieldFormBuilder::class)
        ->args([service('form.factory'), service(\Base\Contract\UnitOfWork::class)->nullOnInvalid()]);

    $services->set(AdminRouteRegistry::class)
        ->arg('$controllerFqcns', [])
        ->arg('$dashboardControllerFqcns', [])
        ->arg('$urlPrefix', '/admin')
        ->arg('$crudActionFqcns', []);

    $services->set(AdminRouteLoader::class)
        ->args([service(AdminRouteRegistry::class), '%kernel.environment%'])
        ->tag('routing.loader');

    $services->set(AdminUrlGenerator::class)
        ->args([service('router'), service(AdminRouteRegistry::class)]);

    // Notifications opened from the back-office land on the record's edit
    // page: replaces base-bundle's null linker (same alias id, this one wins).
    $services->set(\Base\Admin\Notifier\AdminNotificationLinker::class)
        ->args([service(AdminRouteRegistry::class), service(AdminUrlGenerator::class), service(\Base\Database\Repository\Repositories::class)->nullOnInvalid(), service(\Base\Admin\Security\CrudAccessChecker::class)]);
    $services->alias(\Base\Notifier\NotificationLinkerInterface::class, \Base\Admin\Notifier\AdminNotificationLinker::class);


    // Filled by AdminRoutePass: a locator of every CRUD controller, keyed
    // by class, so the menu can read one's entity permission.
    $services->set(\Base\Admin\Security\CrudAccessChecker::class)
        ->arg('$controllers', null)
        ->arg('$authorizationChecker', service('security.authorization_checker'))
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(SecurityVoter::class)
        ->args([service('security.authorization_checker')])
        ->tag('security.voter');

    $services->set(\Base\Admin\Twig\AdminTwigExtension::class)
        // Registry: lets admin_entity_crud() resolve a related entity to the
        // CRUD that manages it, so association chips link themselves.
        // Router: an action linked to a route of its own (linkToRoute).
        ->args([service(AdminUrlGenerator::class), service(\Base\Field\FieldValueResolver::class), service(AdminRouteRegistry::class), service(AdminContext::class), service(\Base\Admin\Security\CrudAccessChecker::class), service('router'), service_closure(\Base\Admin\Menu\MenuBuilder::class), service('security.helper')->nullOnInvalid()])
        ->tag('twig.extension');

    // admin_site_icons(): the site's icons under public/, for the tab of
    // every back office page (the browser asked for /favicon.ico otherwise).
    $services->set(\Base\Admin\Twig\SiteIconTwigExtension::class)
        ->args(['%kernel.project_dir%/public'])
        ->tag('twig.extension');

    // admin_entity_name(): the entity's translated name ("entities" domain),
    // or its class name in plain words - the CRUD pages' title when
    // configureCrud() set no label.
    $services->set(\Base\Admin\Twig\EntityNameTwigExtension::class)
        ->args([service(\Base\Service\TranslatorInterface::class)->nullOnInvalid()])
        ->tag('twig.extension');

    // The registry: its URL prefix (/admin) - every path under it is an admin page.
    $services->set(\Base\Admin\EventSubscriber\NestHeaderSubscriber::class)
        ->args([service(AdminRouteRegistry::class)])
        ->tag('kernel.event_subscriber');

    // The CRUD gate in front of every action of a CRUD's own (#[CrudAction]):
    // the locator of the CRUDs is AdminRoutePass's.
    $services->set(\Base\Admin\EventSubscriber\AdminActionSubscriber::class)
        ->arg('$crudControllers', null)
        ->tag('kernel.event_subscriber');

    $services->set(\Base\Admin\EventSubscriber\ActiveAdminsSubscriber::class)
        ->args([service(\App\Repository\UserRepository::class), service('twig'), service('security.helper')])
        ->tag('kernel.event_subscriber');

    $services->set(LayoutStore::class)
        ->args([service('setting_bag')]);

    $services->set(LayoutArranger::class);

    // Shared by every page that hangs its title/description/action-row
    // customization off the CRUD scope: the CRUD controllers (keyed by
    // slug) and the host's system pages (keyed by "system/<page>").
    $services->set(\Base\Admin\Layout\PageCustomization::class)
        ->args([service(LayoutStore::class)]);

    // ->call('setContainer', ...) below is a manual stand-in for what
    // autoconfigure() would normally wire for any AbstractController
    // subclass (the #[Required] setContainer() setter + the
    // container.service_subscriber tag) - both are autoconfigure-only
    // mechanisms, so with autoconfigure(false) set file-wide above, a
    // controller registered here never gets its container set and 500s
    // the instant it calls $this->isGranted()/$this->json()/etc. Found
    // live via curl against beta while wiring AnalyticsController - the
    // exact same gap was already latent in LayoutController, just never
    // exercised end-to-end before now.
    //
    // A raw `service('service_container')` reference (the first attempt
    // at this fix) turned out to be fragile in a way that only surfaced
    // later: AbstractController::isGranted() calls
    // $this->container->has('security.authorization_checker'), which is
    // a PRIVATE service (confirmed via debug:container) - Symfony's
    // compiled container only keeps a private service's getter method at
    // all if something ELSE happens to reference it directly at compile
    // time, so whether `service_container`->has() finds it depends on
    // incidental compilation luck, not anything guaranteed. Caught live:
    // after a full cache rebuild, every isGranted() call in this file
    // started throwing "The SecurityBundle is not registered" - the
    // private-service getter had been pruned. A service_locator() is
    // Symfony's actual intended mechanism for this exact situation: it's
    // explicitly allowed to reference private services directly
    // (that's the whole point), independent of compile-time pruning.
    // Built to match AbstractController::getSubscribedServices()'s own
    // contract exactly, so every $this->container->get(...)/has(...)
    // call anywhere in AbstractController (not just isGranted()) keeps
    // working.
    $controllerServiceLocator = service_locator([
        'router' => service('router')->nullOnInvalid(),
        'request_stack' => service('request_stack')->nullOnInvalid(),
        'http_kernel' => service('http_kernel')->nullOnInvalid(),
        'serializer' => service('serializer')->nullOnInvalid(),
        'security.authorization_checker' => service('security.authorization_checker')->nullOnInvalid(),
        'twig' => service('twig')->nullOnInvalid(),
        'form.factory' => service('form.factory')->nullOnInvalid(),
        'security.token_storage' => service('security.token_storage')->nullOnInvalid(),
        'security.csrf.token_manager' => service('security.csrf.token_manager')->nullOnInvalid(),
        'parameter_bag' => service('parameter_bag')->nullOnInvalid(),
        'web_link.http_header_serializer' => service('web_link.http_header_serializer')->nullOnInvalid(),
    ]);

    $services->set(LayoutController::class)
        ->args([service(LayoutStore::class), service('localizer')->nullOnInvalid(), service('base.service.icon')->nullOnInvalid()])
        ->call('setContainer', [$controllerServiceLocator])
        ->public(true)
        ->tag('controller.service_arguments');

    $services->set(AnalyticsController::class)
        ->args([service(\Base\Service\Analytics::class), service('translator'), service(\Base\Admin\Widget\TimelineEventRegistry::class)])
        ->call('setContainer', [$controllerServiceLocator])
        ->public(true)
        ->tag('controller.service_arguments');

    // « Démonstration »: omnibridge/demo's switches, where it is installed (omnibase 7.4).
    if (class_exists(\Base\Demo\DemoSwitches::class)) {
        $services->set(\Base\Admin\Controller\DemoController::class)
            ->args([service(\Base\Demo\DemoSwitches::class), service(\Base\Demo\DemoAccountRegistry::class), service('translator'), service(\Base\Admin\Context\AdminContext::class), service(\Base\Admin\Menu\MenuBuilder::class)])
            ->call('setContainer', [$controllerServiceLocator])
            ->public(true)
            ->tag('controller.service_arguments');
    }

    $services->set(\Base\Admin\Controller\TrashController::class)
        ->args([service(\Base\Service\TrashManager::class), service(\Base\Database\Repository\Repositories::class), service('translator'), service(\Base\Admin\Context\AdminContext::class), service(\Base\Admin\Menu\MenuBuilder::class)])
        ->call('setContainer', [$controllerServiceLocator])
        ->public(true)
        ->tag('controller.service_arguments');

    $services->set(\Base\Admin\Controller\RevisionController::class)
        ->args([service(\Base\Database\Repository\Repositories::class)])
        ->call('setContainer', [$controllerServiceLocator])
        ->public(true)
        ->tag('controller.service_arguments');

    $services->set(\Base\Admin\Controller\DashboardWidgetController::class)
        ->args([service(\Base\Admin\Widget\PaletteWidgetTypeRegistry::class), service('translator'), service(LayoutStore::class), service(\Base\Admin\Widget\LinkableEntityRegistry::class)])
        ->call('setContainer', [$controllerServiceLocator])
        ->public(true)
        ->tag('controller.service_arguments');

    // Built-in widget types registered here don't get auto-tagged by
    // AdminBundle's registerForAutoconfiguration() - that's an
    // autoconfigure-only mechanism and this file sets autoconfigure(false)
    // file-wide (same gotcha class as LayoutController/AnalyticsController's
    // setContainer() above). An app-defined widget type needs no such
    // thing - its own autoconfigured services pick up the tag for free.
    $services->set(\Base\Admin\Widget\AnalyticsCardWidgetType::class)
        ->args([service(\Base\Service\Analytics::class), service(\Base\Admin\Widget\TimelineEventRegistry::class), service('translator')])
        ->tag('base.admin.dashboard_widget_type')
        ->tag('base.admin.dashboard_widget_type.palette');

    $services->set(\Base\Admin\Widget\WelcomeWidgetType::class)
        ->args([service('translator')])
        ->tag('base.admin.dashboard_widget_type')
        ->tag('base.admin.dashboard_widget_type.palette');

    $services->set(\Base\Admin\Widget\LinkableEntityRegistry::class)
        ->args([service(\Base\Contract\UnitOfWork::class), service(\Base\Database\Repository\Repositories::class)]);

    $services->set(\Base\Admin\Widget\EntityViewsWidgetType::class)
        ->args([
            service(\Base\Service\Analytics::class),
            service(\Base\Admin\Widget\LinkableEntityRegistry::class),
            service('translator'),
            service(\Base\Admin\Widget\TimelineEventRegistry::class),
        ])
        ->tag('base.admin.dashboard_widget_type')
        ->tag('base.admin.dashboard_widget_type.palette');

    $services->set(\Base\Admin\Widget\CounterWidgetType::class)
        ->args([
            service(\Base\Service\Analytics::class),
            service(\Base\Admin\Widget\LinkableEntityRegistry::class),
            service('translator'),
            service(\Base\Contract\UnitOfWork::class),
            service(\Base\Admin\Router\AdminRouteRegistry::class),
            service('router'),
            service(\Base\Admin\Security\CrudAccessChecker::class),
        ])
        ->tag('base.admin.dashboard_widget_type')
        ->tag('base.admin.dashboard_widget_type.palette');

    // No .palette tag, no constructor args - deliberately excluded from the
    // "+ Add widget" palette (see the class's own docblock: composing a
    // composite is a code-level decision in v1).
    $services->set(\Base\Admin\Widget\CompositeWidgetType::class)
        ->tag('base.admin.dashboard_widget_type');

    $services->set(DashboardWidgetTypeRegistry::class)
        ->args([tagged_iterator('base.admin.dashboard_widget_type')]);

    $services->set(\Base\Admin\Widget\PaletteWidgetTypeRegistry::class)
        ->args([tagged_iterator('base.admin.dashboard_widget_type.palette')]);

    $services->set(\Base\Admin\Widget\TimelineEventRegistry::class)
        ->args([tagged_iterator('base.admin.timeline_event_provider')]);

    $services->set(\Base\Admin\Twig\DashboardWidgetTwigExtension::class)
        ->args([service(DashboardWidgetTypeRegistry::class)])
        ->tag('twig.extension');

    $services->set(\Base\Admin\Twig\DevVersionTwigExtension::class)
        ->args(['%kernel.debug%'])
        ->tag('twig.extension');

    $services->set(\Base\Admin\Menu\MenuBuilder::class)
        ->args([
            service(AdminRouteRegistry::class),
            service(AdminUrlGenerator::class),
            service('router'),
            service('request_stack'),
            service('translator'),
            service('security.authorization_checker'),
            service(LayoutStore::class),
            service(LayoutArranger::class),
            service('localizer')->nullOnInvalid(),
            tagged_iterator('base.admin.dashboard_controller'),
            service(\Base\Admin\Security\CrudAccessChecker::class),
            service('security.csrf.token_manager')->nullOnInvalid(),
        ]);

    // The system pages (settings, API keys) and the sections that fill them:
    // omnibase's own here, each bundle's and the application's tagged
    // base.admin.settings_section (SettingsSectionInterface is autoconfigured).
    $services->set(\Base\Admin\Settings\SettingsSections::class)
        ->args([tagged_iterator('base.admin.settings_section')]);
    $services->set(\Base\Admin\Settings\SiteSettingsSection::class)->autowire()->autoconfigure();
    // The back office's two colours: the settings (admin.theme.*), else the
    // configuration (admin.theme), else the defaults; every colour token
    // derives from them (Base\Admin\Theme\Palette).
    $services->set(\Base\Admin\Theme\AdminTheme::class)
        ->args([service(\Base\Service\SettingBagInterface::class)->nullOnInvalid(), '%admin.theme.primary%', '%admin.theme.secondary%']);
    $services->set(\Base\Admin\Settings\ThemeSettingsSection::class)->autowire()->autoconfigure();
    $services->set(\Base\Admin\Twig\AdminThemeTwigExtension::class)
        ->args([service(\Base\Admin\Theme\AdminTheme::class)])
        ->tag('twig.extension');
    $services->set(\Base\Admin\Settings\SpamKeySection::class)->autowire()->autoconfigure();
    $services->set(\Base\Admin\Controller\SystemController::class)
        ->autowire()->autoconfigure()->public()
        ->tag('controller.service_arguments');

    // Reports (Base\Entity\User\Complaint) and the texts rewritten in the
    // back office (Base\Entity\Layout\TextOverride): CRUD screens and a tile.
    $services->set(\Base\Admin\Controller\Crud\ComplaintCrudController::class)->autowire()->autoconfigure();
    // its actions (#[CrudAction]): handled, dismissed, opened again
    foreach ([\Base\Admin\Controller\Complaint\Handle::class, \Base\Admin\Controller\Complaint\Dismiss::class, \Base\Admin\Controller\Complaint\Reopen::class] as $action) {
        $services->set($action)->autowire()->autoconfigure();
    }
    $services->set(\Base\Admin\Controller\Crud\TextOverrideCrudController::class)->autowire()->autoconfigure();
    $services->set(\Base\Admin\Widget\ComplaintsWidgetType::class)->autowire()->autoconfigure();

    // The old addresses of a site taken over (Base\Entity\Layout\Redirection),
    // the opening hours (the usual week, the days off: Base\Entity\Hours\*),
    // and the phone and address the page's LocalBusiness JSON-LD reads.
    $services->set(\Base\Admin\Controller\Crud\RedirectionCrudController::class)->autowire()->autoconfigure();

    // The screens of the core's own entities (accounts, groups, permissions, connections, tags, taxa,
    // settings, images, attribute adapters, pages), here since omnisense/omnibase 4.0: they extend
    // this bundle's AbstractCrudController. An application replaces one by a controller of its own
    // for the same entity (AdminRouteRegistry: App\ wins).
    foreach ([
        \Base\Admin\Controller\Crud\UserCrudController::class,
        \Base\Admin\Controller\Crud\User\ConnectionCrudController::class,
        \Base\Admin\Controller\Crud\User\GroupCrudController::class,
        \Base\Admin\Controller\Crud\User\PermissionCrudController::class,
        \Base\Admin\Controller\Crud\Thread\TagCrudController::class,
        \Base\Admin\Controller\Crud\Thread\TaxonCrudController::class,
        \Base\Admin\Controller\Crud\Layout\ImageCrudController::class,
        \Base\Admin\Controller\Crud\Layout\SettingCrudController::class,
        \Base\Admin\Controller\Crud\Layout\Attribute\AdapterCrudController::class,
        \Base\Admin\Controller\Crud\Layout\Widget\PageCrudController::class,
    ] as $controller) {
        $services->set($controller)->autowire()->autoconfigure()->tag('controller.service_arguments');
    }
    $services->set(\Base\Admin\Settings\BusinessSettingsSection::class)->autowire()->autoconfigure();
    $services->set(\Base\Admin\Controller\HoursController::class)
        ->autowire()->autoconfigure()->public()
        ->tag('controller.service_arguments');
};
