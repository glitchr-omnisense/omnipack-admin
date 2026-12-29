# Changelog

## 2.2.7

- **Fixed:** the dashboard's cards leave no hole beside or between them. A card of one column goes under the shortest
  column; a wider one opens a line across the grid, which the next wide ones share as long as they fit, and the last of
  them takes what is left of it (not while customizing). Where the window has fewer columns than the layout asks for, a
  size is worth as much of the width as before. A card added, moved or taken away, another size or number of columns are
  followed at once. No setting changes, and a saved layout keeps its order.

## 2.2.6

- **Security:** an account above the one signed in is neither edited nor deleted in the back office. A screen of the
  accounts opened to the administrators (`#[OpenToAdmins]`, `Actions::setPermission()`) let them give a
  super-administrator's account an e-mail and a password, then sign in as them. The edit, the switches, the delete and
  the batch delete now refuse an account that holds a role the account signed in does not, those of its groups and of
  the hierarchy included, and its row has no button for them; the same for a group. Nor does such a screen give a role
  they do not hold, to themselves either (403), by the account's roles or by a group chosen on a screen that has them.
  By default these screens are the super-administrator's to write: for them only an account above theirs is refused. The
  rule is the one of omnisense/omnibase 7.5.3's profile editor.

- **Fixed:** a form sent back refused says so. The page came back at its top with the one message under a field
  further down, and looked saved. Its first line is now "Nothing is saved: 1 thing to correct"
  (`crud/_refused.html.twig`, `role="alert"`, in French, English, German and Japanese), with a link to the first wrong
  field; it stays under the top bar while the form is read. The focus is on that field, its language tab or its folded
  entry opened. The settings page too. Nothing on a form that was not sent. An application with its own copy of
  `crud/_form.html.twig` includes the line itself.

- **Fixed:** a message is under the field it is about. A password, a list or an editor gave theirs to the top of the
  form, without a word about which field (`FieldFormBuilder` sets `error_bubbling` to false on them).

- **Fixed:** an address that another account has, or that is not an address, is said under the field in the accounts'
  forms; the first was a page 500. The core's rules of the groups `new` and `edit` are asked there.

- **Fixed:** correcting one's own account in the back office with a mistake in the form no longer signs one out.

- **Fixed:** the further entries of a long list in a form are refused where the record itself is (a voter that grants
  some records only).

- **Fixed:** in the top bar's search, Enter that ends the conversion of a word being typed (Japanese, Chinese, Korean)
  no longer opens the first answer, and the arrows that choose the conversion no longer move in the list. In a title
  written in its place it no longer ends the writing.

## 2.2.5

- **Fixed:** the settings page saved untouched by a superadministrator no longer turns two-factor authentication and
  passkeys off for every account. Each switch shows what holds while nothing is stored for it, and is stored once it
  is changed, off as well as on; a value already stored always wins. The form is omnibridge/symfony's
  (`LayoutSettingListType`), required from 3.5.2 on.

- **Fixed:** "Add an item" adds one in the forms of the back office (a quote's lines, an option group's options, an
  attribute set's fields, an album's photos, a group's roles). `crud/_form_child.html.twig` printed the list's label
  and widget without its row, where the script finds the new entry (`data-prototype`). A copy of that template an
  application made for this can go.

- **Fixed:** a field's help is printed once in the forms, beside its label; there was a second "?" under the field. A
  field without a label keeps it there.

- **Fixed:** a moment is shown and typed in one time zone in the lists, the records, the forms, the date filters and
  the trash: the visitor's, or the application's (`date.timezone`) when the visitor's is not known. The lists showed
  UTC to everybody; the forms, the pickers' cells and the trash showed UTC to a visitor whose zone is not known (that
  cookie refused, or not there yet), and what was typed was read as UTC.
  - Moments are the columns written in UTC (`datetime`, `datetimetz`, `utc_datetime`, `utc_datetime_immutable`). What
    is stored does not move, and a record saved untouched keeps its date to the minute.
  - Unchanged: `datetime_immutable` (a wall clock), the dates without a time (a `DateField`, a picker that picks a
    day), a field with its own `formatValue()`, a form field with its own `view_timezone` or `model_timezone`.
  - `DateTimePickerField::setTimezone()` is now followed, by the cell and by the form.

- **Fixed:** on a phone, the save button of a form comes first in its bar. The bar's row is wider than the screen there
  and scrolls sideways: the button, last in the row, was off the screen on every edit form and on the settings page.
  From 721 px wide nothing changes.

## 2.2.4

- **Fixed:** Safari's accessibility audit passes the top bar's search. The combobox is now an element holding the
  field (a textbox) and, while it answers, the list of answers (ARIA 1.1's pattern): Safari looks for a textbox or a
  listbox among a combobox's own elements, so the `<input role="combobox">` failed, and so did the empty hidden
  listbox kept in the page. The list is in the page only while it shows something; "no match" is an option that
  cannot be picked. Same look, same keys ("/", Ctrl/Cmd+K, Up/Down, Enter, Escape).

## 2.2.3

- **Fixed:** DoctrineBundle's auto_mapping no longer probes the bundle for mapping files (it maps no entity:
  `mapping: false` prepended, on every entity manager named). Finding none under the package root, it looked under the
  class's folder, `src/config/doctrine`: on macOS volumes shared into Docker Desktop, that lowercase lookup left
  `src/Config` (`Base\Admin\Config`) unopenable, and every container compile failed in the class discovery
  (`RecursiveDirectoryIterator::__construct(.../src/Config): Failed to open directory`).

## 2.2.2

- Menu: a section's guide line runs under the middle of its icon (it sat to its right); the items keep their place.

## 2.2.1

- The release of 2.2.0: its CI stopped at PHPStan, the « Démonstration » screen naming omnibridge/demo's classes,
  which the job does not install.

## 2.2.0

- For omnisense/omnibase 7.4, which moved the demonstration into **omnibridge/demo** (suggested):
  the « Démonstration » screen, its menu entry, the banner and the sign-in note are there where the package is
  installed, as with 7.3's core (`class_exists`, `ignore_missing`); nothing else changes.
- A CRUD's own actions as pages of their own: `#[CrudAction(path, crud: XCrudController::class)]` on a class with
  `__invoke()` (`src/Controller/Admin/<Entity>/<Action>.php`), its services in its constructor, extending
  `Base\Admin\Controller\AbstractCrudAction` for its CRUD's helpers (`findEntity()`, `redirectToIndex()`,
  `renderCrud()`, `crudUrl()`, `unitOfWork()`...). Its name is `name:` or the class's (`MarkDone`: `markDone`): the
  route's name and path, the token id (`admin-action-<name>`), `linkToCrudAction()` and `#[OpenToAdmins]` stay those
  of the method it replaces. Routed by `AdminRouteLoader` before the `{entityId}` catch-all, gated by
  `AdminActionSubscriber` with the CRUD of its route (an application's CRUD extending a bundle's has its actions),
  checked when the container compiles (`AdminRoutePass`: a CRUD named, `__invoke()`, no built-in's or other
  action's name). The complaints' `handle`, `dismiss`, `reopen` are classes now. `crud_action_token_id()` in Twig
  (`admin_action_token_id()` still answers); `AdminRouteRegistry::getCrudActions()` / `getCrudAction()`.
- `#[AdminAction]` is deprecated (removed in 3.0): a subclass of `#[CrudAction]`, every method carrying it works as
  before; `#[CrudAction]` on a method too.
- A list's row buttons always in columns: an action a row does not offer (« Traitée » on a deadline already done)
  keeps its slot, invisible (hidden on a phone's cards).
- Every dashboard card's head the same height (a title and its muted line, present or not): the panels of a row start
  level. While customizing, the mosaic stays (what is arranged is what is seen) and the controls get their room beside
  the group titles too.
- The dashboard as a mosaic: the cards packed by their real height (a grid of fine rows, each card spanning what its
  content needs, measured again when it changes; `dense` packing fills a gap with a later card that fits), so a tall
  card stands beside short ones with nothing left empty. The flex line below two columns.
- The dashboard's greeting first, above the application's cards (it came after them); the other built-in blocks after them.
- The sidebar: a section's items shifted under it along a thin guide line, the hierarchy seen at a glance.
- « Démonstration » (`/admin/demo`, `DemoController`): the super-administrator's screen, in the `demo` environment
  alone, switching which demonstration accounts may sign in - one by one, or the back office's at once (omnisense/
  omnibase 7.3's `Base\Demo\DemoSwitches`, kept outside the database). In the account menu for the super-administrator.
- The back office's sign-in page says, in the demo environment, that it is one and what an account signs in with
  (omnisense/omnibase 7.3's `@Base/demo/_notice.html.twig`; an older core prints nothing).
- The sign-in card centred in a box of its own (`.login-page`), not by the body: anything appended to the body (the
  profiler's toolbar, a password manager's overlay) became the card's flex neighbour and pushed it sideways - the page
  flickered.

## 2.1.1

- A CRUD form draws omnibase's password with its own row (`password2_row`): the lock, the strength bars, the hints and
  the confirmation. The grid asked for its label then its widget, and the type has no widget block: two bare inputs
  came out, under a label of their own (`crud/_form_child.html.twig`).

## 2.0.0

omnibase/admin is the back office of omnisense/omnibase: CRUD screens built from field descriptors, the dashboard and
its widgets, menus, system pages, and the screens of the core's own entities. It names only `Base\` classes and reads
and writes every record through the persistence the site chose (`Base\Database\Repository\Repositories`, the core's
finder language, `Base\Contract\UnitOfWork`): a list, its search, its filters (`Filter::matchWith()`), its pages and
the previous/next record are criteria of the finder language for every entity class, with or without a repository class
of its own; a screen narrows its list with `indexCriteria()` and writes through the `*Record()` hooks. Nothing of an
ORM is part of its API, on Doctrine and on Eloquent alike.
