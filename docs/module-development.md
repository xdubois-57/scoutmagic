# Developing a module

This guide explains how to create a module for ScoutMagic. Modules are self-contained features that integrate with the core system via a standardized manifest and lifecycle.

## Directory structure

```
modules/my_module/
  module.json          # Manifest (required)
  schema.sql           # Database tables (optional)
  drops.sql            # Reviewed column/FK/index/table drops (optional)
  src/
    Api/               # Public contract: interfaces + value objects + your
                       # user-facing exception — the ONLY namespace other
                       # modules and core may name (the architecture test
                       # enforces it)
      MyCapabilityInterface.php
    Controller/
      MyModuleController.php
      ConfigController.php
    Service/
      MyModuleService.php
    Repository/
      MyModuleRepository.php
    Task/
      MyScheduledHandler.php   # module.json scheduled_tasks handlers
  views/
    index.html.twig
    config.html.twig
  help/
    my-module.md       # Contextual help topics (Markdown + front matter)
```

The directory name **must** match the `id` field in `module.json`.

## module.json — full annotated example

```json
{
  "id": "calendar",
  "name": "Calendrier des activités",
  "version": "1.2.0",
  "routes": [
    {
      "path": "/calendar",
      "method": "GET",
      "controller": "Modules\\Calendar\\Controller\\CalendarController",
      "action": "index",
      "menu": "espace_animes",
      "role_min": "identified",
      "label": "Calendrier"
    },
    {
      "path": "/calendar/event/{id}",
      "method": "GET",
      "controller": "Modules\\Calendar\\Controller\\CalendarController",
      "action": "show",
      "menu": "espace_animes",
      "role_min": "identified",
      "label": "",
      "breadcrumb": {
        "label": "Activité",
        "parents": ["Espace membres"],
        "ancestors": [{ "label": "Calendrier", "path": "/calendar" }]
      }
    },
    {
      "path": "/config/calendar",
      "method": "GET",
      "controller": "Modules\\Calendar\\Controller\\ConfigController",
      "action": "index",
      "menu": "configuration",
      "role_min": "admin",
      "label": "Calendrier"
    }
  ],
  "settings": [
    {
      "key": "default_view",
      "default_value": "month",
      "type": "select",
      "label": "Vue par défaut",
      "description": "Type d'affichage par défaut du calendrier"
    },
    {
      "key": "show_past_events",
      "default_value": "1",
      "type": "boolean",
      "label": "Afficher les activités passées",
      "description": "Affiche les activités passées dans le calendrier"
    }
  ],
  "cookies": [
    {
      "name": "calendar_view",
      "category": "functional",
      "purpose": "Mémorise le type d'affichage choisi (mois/semaine)",
      "duration": "1 an"
    }
  ],
  "scheduled_tasks": [
    {
      "key": "send_reminders",
      "handler": "Modules\\Calendar\\Task\\SendRemindersHandler"
    }
  ],
  "storage": {
    "attachments": {
      "role_min": "identified"
    }
  },
  "notifications": [
    {
      "id": "calendar.event_published",
      "label": "Nouvelle activité",
      "description": "Un nouvel évènement a été ajouté au calendrier.",
      "group": "Calendrier",
      "role_min": "identified",
      "channels": { "in_app": "default_on", "push": "default_on", "email": "default_off" }
    }
  ],
  "emails": [
    {
      "id": "calendar.multiday_event_reminder",
      "label": "Rappel d'évènement sur plusieurs jours",
      "description": "Envoyé au staff de la section quelques jours avant un évènement qui dure plus d'une journée.",
      "default_subject": "Rappel — {{ event_title }}",
      "template": "@calendar/email/multiday_event_reminder.html.twig",
      "variables": [
        { "name": "event_title", "label": "Titre de l'évènement", "example": "Week-end de section" }
      ]
    }
  ],
  "offline": [
    {
      "path": "/calendar",
      "label": "Calendrier",
      "role_min": "public"
    }
  ],
  "seo": [
    { "path": "/calendar" }
  ]
}
```

## `visible_when` — a module only some installations see

`"visible_when"` (top level, list of installation-flag names, default `[]`) gates a module on the *kind* of installation it is running on (ARCHITECTURE.md §8.49). It replaced the older boolean `receiver_only`, which could not express "the reference installation **or** a local one".

```json
{
  "id": "test_tools",
  "visible_when": ["reference_installation", "local_installation"]
}
```

Absent or `[]` means **always visible** — that is every module's default. When the list is non-empty, `ModuleManager` filters the manifest out of `discoverModules()` on any installation where none of the flags holds, which removes its routes, menu entries, registry listing and scheduled tasks in one stroke.

The known flags — the complete list lives in `Core\Module\InstallationProfile::KNOWN_FLAGS`, and the manifest is validated against it:

| Flag | Holds when |
| --- | --- |
| `statistics_receiver` | this installation is the one usage statistics are reported to (`base_url` matches `statistics_destination`). |
| `reference_installation` | `base_url`'s host is `scoutmagic.be` (a `www.` prefix is equivalent; another subdomain is not). |
| `local_installation` | the host is `localhost`, `127.0.0.1` or `::1`, or its last DNS label is `test`, `local` or `localhost`. |

Four things to know before using it:

- **The semantics are OR.** The module is visible as soon as *any* listed flag holds — never "all of them". A list of two flags widens visibility, it does not narrow it.
- **Every flag is decided from the `base_url` setting**, never from the `Host` header, which is attacker-supplied on every request. An empty or unparseable `base_url` yields no flag at all: "unknown" never reads as "match".
- It is **ergonomic, not a security boundary.** The real protection is that a module which is never loaded registers no routes at all. Do not use it as access control.
- It is **strictly validated.** A non-list, a non-string element, a duplicate, or a flag name that is not in `KNOWN_FLAGS` is a load-time `ModuleException` naming both the offending value and the known set. Getting it wrong hides the module on every installation, and the symptom — a module that silently does not exist — is close to undebuggable, which is precisely why a typo must not be silent.

Two modules use it today: `support_dashboard` (`["statistics_receiver"]`) and `test_tools` (`["reference_installation", "local_installation"]`, ARCHITECTURE.md §8.63). This is not a general "hide a module" mechanism — adding a flag means adding it to `InstallationProfile::KNOWN_FLAGS`, and every flag has to be answerable from `base_url` alone.

## Manifest validation rules

- **id**: required, must match directory name.
- **name**: required, non-empty string (displayed in UI, in French).
- **version**: required, semver format (`x.y.z`).
- **routes**: each entry must have `path`, `controller`, `action`, `menu`, `role_min`.
  - `menu`: one of `notre_unite`, `espace_animes`, `espace_chefs`, `espace_admin`, `configuration`.
  - `role_min`: one of `public`, `identified`, `intendant`, `chief`, `admin`, `superadmin`.
  - A route's `role_min` must not be more permissive than its menu's minimum role.
  - `method`: optional (defaults to `GET`).
  - `label`: if non-empty, the route is added to the menu with this label.
  - `menu_order`: **required on any route that declares a `label`**, and `Tests\Architecture\MenuEntriesDeclareTheirPlaceTest` fails without it. It is where the entry sorts in its menu, on **one scale shared with every other entry of that menu, core pages included** — lower first. The manifest still defaults it to `100` for a route with no label, which is nothing anyone sees. Use 1–599, leaving gaps of 10; 600 and up belongs to the free-text pages a unit writes itself (`Core\Page\TextPageMenuProvider::ORDER_BASE`), which always come last. Only *dynamic* entries have a rank above the scale — `espace_animes`'s per-member pages, always first — so a module page with a low enough number now precedes a core page, which it could not before.
  - `menu_icon`: optional string, the Bootstrap Icons class drawn beside the entry — `"bi-calendar3"`, `"bi-mortarboard"`. Validated at load time against `/^bi-[a-z0-9-]+$/`, so a typo is a `ModuleException` rather than an invisible glyph, and an empty string is the same as omitting the key. **Declare one on every labelled route**: every sub-page entry starts with an icon, in the same box the per-member entries use for their avatar, so all the labels in a menu line up — an entry without one leaves a hole in that column, which reads as a rendering defect rather than as a choice. Pick from the vocabulary already on screen where one fits (`bi-people`, `bi-cash-coin`, `bi-images`, `bi-calendar3`); §7.4 of design.md fixes only the four action icons, not these.
  - `menu_group`: optional string, naming which **titled column** of its menu the entry is drawn in on the desktop mega-menu. Nothing to do with `menu_order` above: `menu_order` decides where in a list an entry lands, `menu_group` decides which column draws it. The vocabulary is closed per menu and declared once in `Core\View\MenuBuilder::MENU_GROUPS` — `espace_animes`: `mes_membres`, `pages`; `espace_chefs`: `ma_section`, `activites`, `communication`, `gestion`; `espace_admin`: `membres_annee`, `contenu`, `services`, `suivi`; `configuration`: `unite_donnees`, `site`, `modules`, `exploitation`; `notre_unite` is not grouped and accepts none. A value not declared for that route's own `menu` is a load-time `ModuleException`, exactly like an invalid `menu` — a free string would let two modules write "Gestion" and "gestion" and produce two columns meaning the same thing. Columns are drawn in `MENU_GROUPS`' declaration order, never by `menu_order`, which still sorts *within* a column — so a module page and a core page can share one (`finance`'s "Finances" sits under `gestion` beside core pages). **Declare one on every labelled route of a grouped menu**: the architecture test above fails otherwise. Omitting the key falls back to that menu's last declared column, which is a page drawn somewhere nobody chose. A module's own configuration page under `configuration` belongs in `modules`.

  - `breadcrumb`: optional. When present, `label` is required (the page's own default breadcrumb label — a Controller can still override it per-request with a `breadcrumb_current` context variable, e.g. for a dynamic member/article title). A route with no `breadcrumb` key is not an error — the bar simply stops at the home icon for that page. Rendered by `partials/breadcrumb_bar.html.twig`, included from `base.html.twig`, visible at every width (pure CSS — never a security boundary, same principle as menu visibility, SECURITY §3). Core routes declare the exact same shape as this route's 6th `Core\Http\Router::addRoute()` argument — see the core route table in `public/index.php`. **Two optional keys name the intermediate steps, and they are not interchangeable:**
    - `parents`: an array of ancestor labels each naming a *menu* (`Core\View\MenuBuilder`'s `label`, e.g. `"Espace membres"` — core routes derive this string from `MenuBuilder::labelFor()` rather than hardcoding it, since `public/index.php` has PHP to call that from; a `module.json` breadcrumb has no such option, being plain JSON, so it keeps its own hardcoded copy — keep it in sync with `MenuBuilder::MENUS` by hand). **A parent is never a link to a page**: clicking one opens that menu instead (the desktop mega-menu panel, or the mobile offcanvas with the matching section expanded), because most menu categories have no landing page at all and the ones that do would send everyone to an arbitrarily chosen member of the set. A label matching no current menu renders as plain text, never an invented URL.
    - `ancestors`: an ordered, outermost-first array of `{label, path}` naming real ancestor **pages** — `[{"label": "Calendrier", "path": "/calendar"}]` above an activity, `[{"label": "Actualités", "path": "/news"}]` above an article. **These do render as real links**, which is the whole point: a detail page otherwise offers no way back up to its list, and the site has no back button by convention (`design.md` §7.3). Declare **one fixed ancestor**, statically — a page reachable from several lists shows the one you chose here, with no referrer sniffing and no session state. `path` must be a concrete page: a relative path or a `{placeholder}` is a load-time `ModuleException`, since an ancestor is a list URL and there is nothing to resolve a placeholder against. Point it at the **bare list**, never at a filtered or searched variant of it — the browser's back button already restores that state. A step whose route the visitor's role cannot reach is dropped by `Core\Http\Router::ancestorTrailFor()` rather than linking to a 403, and so is one naming no declared route at all (a module the admin disabled degrades quietly). `tests/Core/Http/BreadcrumbAncestorRoutesTest` fails on an ancestor naming no route, or one stricter than the page under it.
    - When the ancestor genuinely depends on the row being shown — a booking under *its* asset, a form's responses under *their* article — it cannot be declared here. Pass a `breadcrumb_trail` context variable from the Controller instead (`array<int, array{label: string, url: string}>`); it renders after the declared ancestors, in the same link style.
- **settings**: optional, each entry must have `key`, `type`, `label`, `description`, and may declare `default_value` and `editable` (bool, default `true`). **Changing a `url` setting's `default_value` in a later release reaches installed sites**: a value still equal to the previous default was never customised, and moves to the new one on the first boot of that release; a value someone changed is never touched, and no other type ever moves (`Core\Config\SettingRepository::updateDefaultValue()`, ARCHITECTURE.md §8.4). So a default is a promise about never-customised values everywhere, not only on fresh installs — and one key has one declared default: register the same key from two places with two defaults and a never-customised value is dragged back and forth.
- **cookies**: optional, each entry must have `name`, `category`, `purpose`, `duration`.
  - `category`: one of `necessary`, `functional`, `analytics`.
- **scheduled_tasks**: optional, each entry must have `key`, `handler` (FQCN).
- **storage**: optional, keys are subdirectory names, values have `role_min`.
- **notifications**: optional, each entry must have `id`, `label`, `description`, `group`, `role_min`, `channels`.
  - `id`: must be prefixed `"{module_id}."` (e.g. `calendar.event_published`).
  - `role_min`: same role list as routes — the minimum role a recipient must currently hold to actually receive it (re-checked at send time, not at whatever moment the caller built the recipient list).
  - `channels`: an object with exactly the keys `in_app`, `push`, `email`, each one of `on` (always sent, member can't opt out), `off` (never sent, member can't opt in), `default_on`/`default_off` (member can override on the preferences page). See the Notifications section below.
  - `default_on_role_min`: optional, must be at or above `role_min`. The role from which this type's `default_on` channels actually start on — below it the type still appears on the preferences page with the same switches, all starting off. For a type that is genuinely useful to two audiences with opposite expectations — say `role_min: "admin"` + `default_on_role_min: "superadmin"`, so whoever runs the site is told without asking, and an admin can ask. Only do this when the type's link opens for every role it is offered to: a notice leading to a page above the reader's role is a dead link. Omit it (the usual case) and the declared defaults apply to everybody the type is offered to.
- **emails**: optional, each entry must have `id`, `label`, `description`, `default_subject`, `template`.
  - `id`: must be prefixed `"{module_id}."` (e.g. `calendar.multiday_event_reminder`).
  - `editable`: optional boolean, defaults to `true`. `false` for any authentication e-mail — the refusal is enforced server-side, not by hiding a button.
  - `variables`: optional list of `{name, label, example}`. `name` is a lowercase identifier, unique within the entry; it is substituted as a plain string and never evaluated. See the E-mails section below.
- **offline**: optional, each entry must have `label`, `role_min`, and either a fixed `path` or a `provider` with its `prefix`. See the Offline pages section below.
- **seo**: optional, each entry is either a fixed `path` or a `provider` (an existing class implementing `Core\Seo\SeoPageProvider`) with its `prefix`; no other field. See the Search engines section below.
- **requires**: optional array of module ids this module cannot function without (hard dependencies). Must be non-empty strings, without duplicates, and never the module's own id. See the Hard dependencies section below.
- **enabled_by_default**: optional boolean, defaults to `false`. When `true`, the module is activated automatically the very first time it is discovered on disk (no `module_registry` row yet) — no admin action needed. An admin's later explicit deactivation always sticks; this never re-activates a module that already has a registry row.
- **member_merge_stays**: optional non-empty string, in French: what of this module's rows stays on the absorbed identity when two member records are merged (issue #1462). The merge screen lists it, under « Ce qui resterait sur la fiche recréée », for every enabled module that declares one. A module whose schema holds a member (a `…member_id` column, or a foreign key onto `members(id)`) must either ship a `Core\Member\Duplicate\MemberMergeListener` registered through `$registerMemberMergeListener` in `public/index.php` — most simply a `RepointingMergeListener` subclass listing its columns — or declare this; `Tests\Architecture\ModuleMemberReferencesFollowTheMergeTest` holds every module to it (ARCHITECTURE.md §8.80).
- **restore_keeps**: optional list of this module's own tables (each name prefixed by the module id) whose current rows a restore must not lose (issue #2201): a promise made to somebody outside the site since the restored date — a payment communication never given twice — not the unit's data. Their rows are added to the restored ones by primary key, even when the archive comes from another installation, so such a table must name nobody and refer to no other row. `Core\Maintenance\Restore\RestoreStateSnapshot` does it.
- **privacy**: optional object with the keys `declarations` and/or `data_provider` (at least one), each the fully qualified name of a class **in the module's own namespace** (`Modules\MyModule\…`). Any other key, an empty object, a value that is not a class name or a class of another namespace is a load-time `ModuleException`. Whether the class exists and implements its interface is checked where the core builds it, and by `Tests\Core\Privacy\PrivacyCompositionParityTest`, never by the manifest (which must not autoload). See « Declaring your processing » below.

## Controller conventions

- Extend `Core\Http\Controller\AbstractController`.
- Use `$this->render('@my_module/index.html.twig', [...])` for views (Twig namespace matches module id).
- Receive the Twig `Environment` via constructor.
- All controllers are instantiated by the FrontController using the registered Twig environment.

Example:

```php
<?php

declare(strict_types=1);

namespace Modules\Calendar\Controller;

use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Twig\Environment;

class CalendarController extends AbstractController
{
    public function __construct(protected Environment $twig)
    {
    }

    public function index(Request $request, array $params): Response
    {
        return $this->render('@calendar/index.html.twig', [
            'events' => [],
        ]);
    }
}
```

## CSRF token in a form (`csrf_field()`)

Every `<form method="post">` carries one, no exceptions (`AGENTS.md`
§ Security checklist). The Twig function writes the whole hidden input:

```twig
<form method="post" action="/mon-module/enregistrer">
    {{ csrf_field()|raw }}
    …
</form>
```

The function is registered with `['is_safe' => ['html']]`
(`Core\View\TwigFactory`), so **`|raw` is a no-op** and plain
`{{ csrf_field() }}` produces exactly the same markup. Write the filter
anyway, every time: a reader auditing which templates emit raw HTML greps
for `|raw`, and a call site without it is one that grep misses — including
the ones that are safe by construction. Precisely because nothing breaks
when the two forms drift apart, they drift, so this is the one form and
`Tests\Core\View\UxConventionsTest::testCsrfFieldIsAlwaysWrittenWithTheRawFilter`
keeps it that way.

Do NOT hand-write the input: the token itself comes from
`Core\Security\CsrfGuard::generateToken()`, and a template composing the
markup around it is a template that has to remember to escape it.
`csrf_token()` exists for the one case that genuinely needs the bare value
(a `<meta>` tag a fetch() reads).

The controller side is `$this->guardCsrf($request, '/where/to/go/back')`
— see `AbstractController`; the guard is never called by the router.

## Refusing: `notFound()` and `forbidden()`

A refusal is a page, never a sentence served as the whole document.

```php
return $this->notFound();                                  // errors/404
return $this->forbidden('Seul un modérateur…', $request);   // errors/403
```

`new Response('Seul un modérateur…', 403)` renders that sentence as the
entire body: no stylesheet, no theme, no navigation, no way back. In the
**installed PWA** there is no browser chrome either, so what the member
actually gets is one black line on a white page — in the middle of a
dark-mode session. That is what these two helpers exist to stop; the
message itself is worth keeping and is passed straight through to the
page.

Pass `$request` whenever the route is also reachable by `fetch()`. The
refusal then comes back as `{"error": "…"}` with the 403 instead of a
page, which is what a caller that reads `data.error` shows inline — the
group composer (`groups.js`) is the one that does.

The other callers there branch on `response.ok` alone (the delete and
moderation forms, the reaction form) and fall back to a real
`form.submit()` on any failure, JSON body or not. That fallback is no
longer the bug it was: a genuine form submit carries no
`X-Requested-With`, so `forbidden()` answers it with the site's themed
403 page rather than the bare text body that started all this. It is
still a whole-page navigation, so a route worth answering inline needs
its caller taught to read `error` — passing `$request` alone does not do
it.

The message is French, a full sentence, and says what happened
(`AGENTS.md` § Language). `forbidden()` with no message falls back to the
site's general "Vous n'avez pas les permissions nécessaires…".

## Selection components: select bar and nav rail

The site has **two** selection components, for two genuinely different
needs. They share no markup and no JS. Picking between them is not a
preference:

> **The rule**: *fixed set, declared in code, short labels → nav rail.
> Open-ended set, coming from the database → select bar.*

| Need | Component | Shape |
|---|---|---|
| Pick a piece of **data** — a section, a calendar, an account, a rentable asset, badges. The list is data-driven, grows with the unit, labels are long. | **Select bar** (`partials/select_bar.html.twig`) | One full-width row: field name + current value + chevron, opening a disclosure panel with the full list. |
| Move between the fixed **sub-pages or views of one page** — finance pages, rental management pages, groups tabs, a status filter declared in code. The set is small, fixed, short-labelled. | **Nav rail** (`partials/nav_rail.html.twig`) | One horizontally-scrollable row of underlined tabs, never wrapped, never folded, selected tab auto-centred. |

Both render **every item server-side**. Neither hides anything: no `+N`
overflow chip, no client-side fold, no post-render DOM measurement. The
single component these replaced did all three, and on a phone it served
both needs badly — `/finance` could show four rows of chips before the
first line of content.

Do **not** add a use-case-specific parameter to either one (no
`is_section`, no `for_finance`). If a call site seems to need one, it is
using the wrong component — re-read the rule above.

### Select bar (`partials/select_bar.html.twig`)

```twig
{% include 'partials/select_bar.html.twig' with {
    picker_id: 'my-picker',
    label: 'Section',
    items: [
        { id: 1, label: 'Louveteaux', sublabel: 'Meute', color: '#f5a623', badge: null, selected: true },
        { id: 2, label: 'Éclaireurs', sublabel: 'Troupe', color: '#4a90d9', selected: false }
    ],
    mode: 'single',
    base_url: '/my-page?item=',
    empty_text: 'Aucun élément disponible.'
} %}
```

**Item fields**: `id` and `label` required. `sublabel` and `badge` are
optional and appear on the panel row. `color` (optional hex string) draws
a small dot; always source it from whatever this app's single color source
of truth is for your data (e.g. `Core\Member\SectionService::colorForSection()`
for anything section-derived) — never recompute or hardcode a color here.
`selected` (bool) marks the current selection(s).

**Other parameters**: `label` is the field name shown as a caption above
the current value. `extra_query` is appended to every row's href.
`empty_text` replaces the whole control when `items` is empty.
`none_selected_text` is the trigger's value when nothing is selected.
`count_label` is the plural noun the `multi` trigger uses when more than
one item is selected (« 2 badges »).

**The panel is a native `<details>`/`<summary>`** — never a Bootstrap
offcanvas, a modal, or a `<select>`. The precedent is
`modules/groups/views/list.html.twig`, which uses one because it "opens,
closes and announces its own state with no JavaScript at all". That is
what preserves the JS-off guarantee: an offcanvas panel could never be
opened at all with JS off, which would break every page on the offline
list of `Core\Offline\OfflineWhitelist` (`/calendar`, `/trombinoscope`,
`/notifications`). The panel is anchored under the bar with its own
`max-height` and scroll — not a fixed bottom sheet, so there is no
backdrop, no scroll-lock and no iOS safe-area handling to get wrong.

**Modes**:
- `single` — panel rows are `<a href="{{ base_url }}{{ item.id }}{{ extra_query|default('') }}">`.
  Selection needs no JS at all: a plain click, a screen reader, a JS-off
  browser and a cached offline page all already work. `aria-current="true"`
  marks the selected row.
- `multi` — panel rows are `<button aria-pressed>` toggled by
  `public/assets/js/select-bar.js`, which dispatches a `select-bar:change`
  `CustomEvent` (`detail: { selectedIds }`) on the picker container after
  every toggle. **The partial and its JS never persist a selection
  themselves** — listen for that event and do whatever your case needs (a
  cookie, a form submit, a fetch call). The panel stays open across
  toggles, which is native `<details>` behaviour and needs no code. The
  trigger summarises the selection (« Aucun badge » / « Infirmier » /
  « 2 badges ») rather than drawing every pick.

`window.SelectBar.setSelected(pickerId, id, selected)` is the escape hatch
for a `multi` caller that must correct a selection from outside a user
click — typically reverting its own optimistic toggle after the server
rejects it. It applies the same visual update a click does but **never
dispatches `select-bar:change`**, so correcting a rejected toggle cannot
loop back into your own listener.

**Degenerate cases**: zero items renders `empty_text` and no control at
all. A single item in `mode: single` renders as static text — no chevron,
no `<details>` — because navigating to the only option is a no-op; its
sublabel, badge and colour dot still show, since they describe the value
rather than being part of choosing one. `mode: multi` keeps its control at
one item, because "assigned or not" is still a real choice.

### Nav rail (`partials/nav_rail.html.twig`)

```twig
{% include 'partials/nav_rail.html.twig' with {
    picker_id: 'my-page-picker',
    items: [
        { id: '/my/page', label: 'Vue A', selected: true },
        { id: '/my/page/other', label: 'Vue B', selected: false }
    ],
    base_url: '',
    extra_query: '?filter=3',
    aria_label: 'Pages de mon module'
} %}
```

Bootstrap's own `nav nav-underline` + `flex-nowrap` + `overflow-auto`, so
nothing here duplicates a Bootstrap component. `id` and `label` are
required, `selected`, `color`, `icon` and `align_end` optional. The link is
`{{ base_url }}{{ item.id }}{{ extra_query }}`, so an `id` may equally be
a numeric id or a full path. `aria-current="page"` marks the selected tab.
`public/assets/js/nav-rail.js` scrolls that tab into view (honouring
`prefers-reduced-motion`) and does nothing else — the rail is complete and
operable without it.

`align_end` pushes an item, and everything after it, to the far end of the
row (a plain `ms-auto`). Use it for the one tab that **leaves** the page
the rail navigates — the news module's article tabs end on « Finance »,
which opens `/finance/receivables` — so it does not read as one more view
of the same page. It is about layout, never about a use case: it names no
module, which is the line the "no `is_section`, no `for_finance`" rule
draws. An overflowing rail is unaffected, since an auto margin resolves to
zero and the row scrolls as before.

Underlined tabs here are a deliberate, approved **partial reversal of
UX-convergence decision #4** ("nav-pills → chips"); see `design.md` §7.6.
Chips remain wrong for sub-navigation — but so were pills.

### `picker_id`

Unique per instance on a page, for either component: it becomes the DOM
id, and it is what `window.SelectBar.setSelected` and your own scripts
grip. Two instances on one page need two different values (the Staffs
page uses `'badge-picker-' ~ member.memberYearId`).

### Touch sizing

Never write `style="min-height:44px"` in either component or in a mapping
layer over it. The `<summary>` and the rail's tabs carry `.tap-target`,
which `app.css`'s `pointer: coarse` block sizes — that block is the only
place touch sizing lives (`design.md` §7.2), and an inline style would
override it including the desktop restore.

### Thin mapping layers — the pattern to copy

Three shipped examples, none of which owns any presentation of its own;
each only maps its domain data into the generic item format and includes
the component:

- `core/View/templates/partials/section_picker.html.twig` — sections →
  select bar (`mode: single`).
- `modules/calendar/views/partials/calendar_picker.html.twig` — calendar
  options → select bar (`mode: single`), keeping `extra_query` so the
  displayed month survives switching calendar.
- `core/View/templates/partials/page_picker.html.twig` — a `pages[]` list
  → nav rail, with the longest-match selection rule (`/finance/movements/12`
  selects « Mouvements », never also « Tableau de bord »).

A page's `url` is both the link and the match key, so a call site whose
views share one route selects by passing a **synthetic `current_path`**
rather than the global — `groups/list.html.twig` and the news module's
`_form_tabs.html.twig` both do it, the latter because « Édition » and
« Aperçu » are one route told apart by `?tab=preview`. That is the
supported way to use the layer, not a workaround.

Their include signatures are the point: a layer's callers never change
when the component underneath does. All eight call sites of
`section_picker` and `page_picker` were untouched when both were moved
off the old chip picker. If you find yourself editing a call site to
accommodate a component change, the layer's signature has drifted and
that is the bug.


### Search picker (`partials/search_picker.html.twig`)

The third case, outside the rule above: **a list too long to show at all**
— every upcoming event of every calendar, a unit's whole history of stays.
The reader types, the page asks the server, the reader clicks a result, in
single or multiple choice. ARCHITECTURE.md §8.30bis has the reasoning.

```twig
{% include 'partials/search_picker.html.twig' with {
    picker_id: 'carpool-events',
    search_url: '/covoiturage/evenements/recherche',
    field_name: 'event_ids',
    label: 'Évènements concernés',
    mode: 'multiple',
    options: shortlist,
    selected: retained,
    placeholder: 'Chercher un évènement, un calendrier, une section…',
    empty_label: 'Aucun évènement ne correspond.',
} only %}
<script src="{{ asset('/assets/js/search-picker.js') }}"></script>
```

`mode` is `single` (the default) or `multiple`, which posts
`field_name[]`; `options` is the `[{value, label}]` list shown without
JavaScript, `selected` the `[{id, label}]` rows already chosen; `required`
(single mode) is kept on the search box once the script has taken over.

The endpoint behind `search_url` receives `q` and answers with
`Core\View\SearchPickerResult::payload($results)` — a list of
`SearchPickerResult(id, label, subtitle?, badge?, warning?)`. Never an array
literal of your own: the shape is the contract.

Three things the component does that a copy would forget:

- **Without JavaScript, the form still works.** The partial renders a real
  list holding `options` plus every `selected` row, under the same name the
  script posts; the script removes it when it takes over. Give `options` a
  useful shortlist — it is the whole control for a reader whose script did
  not load.
- **A retained row never comes back as a suggestion**, and a search that
  matches nothing says so with `empty_label`.
- **`search-picker:change`** is dispatched on the picker after every choice
  and removal, `detail.selected` holding the retained rows with every field
  the server sent — listen to it to react to the combination chosen.

## Placing something on a map (`Core\Geo`)

A module whose rows have a location — a camp field, a carpool destination —
uses the core's map rather than a copy of it (ARCHITECTURE.md §8.119):

- **Declare the point columns** in your table, under exactly these
  names: `latitude DECIMAL(9, 6) NULL`, `longitude DECIMAL(9, 6) NULL`,
  `coordinates_are_manual BOOLEAN NOT NULL DEFAULT FALSE`,
  `geocoded_at DATETIME NULL` and `geocoding_revision INT UNSIGNED NOT NULL
  DEFAULT 0` (plus `updated_at`).
- **Write them only through `Core\Geo\GeoPointStore`**, built with your
  table name: `setManual()` for a point a human typed or dragged (it locks
  the row against every automatic write), `release()` for « Réinitialiser »
  (#1678 — the only write that lifts that lock, and only when the form
  asked for it), `recordGeocoding()` for an automatic result
  (a failure is stamped and erases nothing), `forgetGeocoding()` when the
  address changed (it also drops the automatic point found for the old
  one). **A task that looked an address up for a row it read earlier passes
  that row's `updated_at` and `geocoding_revision` to `recordGeocoding()`**
  (#1701, #1911 — declare `geocoding_revision INT UNSIGNED NOT NULL DEFAULT 0`
  next to the four point columns, and carry it on the entity the task reads;
  it is what refuses an answer when the address was saved in the same second
  the task read the row): the lookup takes
  seconds, and an address saved meanwhile must not receive the answer for the
  old one — the call records nothing, returns false, and leaves the row in
  the queue. Say nothing about a refused answer (no « unknown address » line
  for an address the row no longer has). Parse a form's two boxes with `GeoPoint::fromInput()`
  and let its `GeoPointException` reach the reader.
- **Geocode in a scheduled task, one row per run**, re-arming itself while
  rows are pending, and seeded only when something is pending — the shape
  of `Modules\Camps\Task\GeocodePlacesHandler`, with the call inside
  `Core\Geo\GeocodingThrottle::run()` (busy: re-arm, stamp nothing). Never
  on a page load:
  `Core\Geo\GeocodingService` calls a free third-party service allowed one
  request per second. A form that must find an address while it is being
  filled in goes through `Core\Geo\AddressLocator` instead — cached,
  throttled site-wide and per account (`ARCHITECTURE.md` §8.119) — from a
  route of your module, never from the browser.
- **A form that asks for a point uses the core's point picker** (#1353,
  ARCHITECTURE.md §8.119), never a map of its own: the map and the two
  coordinate fields are always shown, a click or a touch places the pin, a
  drag moves it, typing places it too, « Réinitialiser » gives a
  hand-placed point back to the address (#1678), and leaving the address
  field looks the address up through your route.

  ```twig
  {% include 'partials/point_picker.html.twig' with {
      id_prefix: 'place',                  -- ids: place-latitude, place-longitude
      latitude: values.latitude, longitude: values.longitude,
      manual: point_is_manual,             -- PointSubmission::showsManual()
      automatic: values.point_automatic|default('0'),
      point_address: values.point_address|default(''),
      reset: values.point_reset|default('0'),   -- a refused form's reset
      address_field: 'place-address',      -- id of your address input, or
      -- address_fields: [['street'], ['postal', 'city'], ['country']]
      -- address_needs: ['postal', 'city'] -- one of them, or no lookup
      address_status: 'place-address-status', -- id of a <p> under it
      locate_url: lookup_on ? '/my-module/adresse' : '',
      legend: 'Coordonnées', pin_label: 'Entrée du terrain',
      address_label: 'Adresse du lieu', help: 'Facultatif : …',
  } only %}
  ```

  Link `/assets/vendor/leaflet/leaflet.css` and `/assets/css/components.css`
  (the map's height) in `{% block stylesheets %}`, and load `leaflet.js`,
  `map.js` then `point-picker.js`. On the server, read the form with
  `Core\Geo\PointSubmission::fromInput($input, $address)`: save its
  `point` with `GeoPointStore::release()` when it is a `reset`,
  `recordGeocoding()` when it is `automatic`, `setManual()` otherwise, and
  only when `changes()` says it differs from what is saved. Carry
  `point_reset` over a refused form, as you carry the other four. A script of yours that fills the address itself calls
  `window.ScoutMagicPointPicker.wire(box).locate()`; a picker inside a block
  shown later calls `refresh()` when the block appears.
- **Draw with `public/assets/js/map.js`** (`window.ScoutMagicMap.create()`),
  loaded after `/assets/vendor/leaflet/leaflet.js`, and set `$mapTileOrigin
  = \Core\Geo\MapTiles::ORIGIN` in your wiring block of `public/index.php`
  so the CSP lets the tiles through. Never name the tile host in your own
  script: `Tests\Core\Geo\MapTilesTest` fails on it.
- **Say so in your module's `PRIVACY.md`**: the tiles hand the reader's IP
  to OpenStreetMap, and the geocoder sends it an address
  (`modules/camps/PRIVACY.md`, « Fond de carte et géocodage », is the
  passage to follow).

## Contributing menu entries (`Core\Module\MenuEntryProvider`)

A module's own pages get their menu entry from `module.json` automatically — a route with a non-empty `label` becomes one. Use this hook only for entries the manifest cannot express: one per row of your own data, or one that depends on who is looking.

```php
class MyMenuHookService implements \Core\Module\MenuEntryProvider
{
    /** @return \Core\Module\MenuEntry[] */
    public function getMenuEntries(?string $email): array
    {
        // Runs on EVERY request that builds a menu. Keep it to a bounded
        // indexed query or two — never an N+1 walk, never a write.
        return [
            new \Core\Module\MenuEntry(
                \Core\View\MenuBuilder::MENU_NOTRE_UNITE,
                'Local Saint-Georges',
                '/locations/local-saint-georges'
            ),
        ];
    }
}
```

`$email` is the authenticated visitor's address, or **null for an anonymous visitor**. A provider contributing public entries ignores it; one contributing per-visitor entries returns `[]` when it is null.

Wire it in `public/index.php`, inside your module's own conditional block, with `Core\View\DynamicMenuRegistrar` — see ARCHITECTURE.md §7.4 for why the composition root has to call back into `MenuBuilder` there rather than earlier, and use the registrar rather than hand-writing the re-derivation (a copy that drops the active-page refresh yields a correct page with no nav highlight, which no route test catches).

**A menu entry is never a permission.** `MenuEntry::$roleMin` filters display only; the route it points at carries its own `role_min`, and any per-object rule is re-checked server-side in the controller.

## Reacting to a Desk import (`Core\Import\DeskImportListener`)

If your module stores references to `members.id` — a per-object permission grant, an assignment, an ownership — it has derived state to re-sync when the roster becomes authoritative again.

```php
class MyDeskImportListener implements \Core\Import\DeskImportListener
{
    /** @param int[] $activeMemberIds */
    public function onDeskImportCompleted(int $scoutYearId, array $activeMemberIds): void
    {
        // Deactivate, never delete — see below.
    }
}
```

Two rules, both learned the hard way by core itself:

- **Listeners run inside the import transaction**, so a listener that throws rolls the whole import back. Keep the work to bounded, idempotent queries; never a mail send or an HTTP call.
- **Deactivate, never delete.** A member missing from one import (a data-entry slip, a late registration) must come back without an admin re-granting anything, while a member who genuinely left loses access immediately. Journal a **count**, never the member ids — "who has access to what" must not become readable as personal data in the journal.

## Contributing an attention point (`Core\Attention\AttentionPointProvider`)

The page **Espace chefs d'U > Points d'attention** shows what is currently not right about the unit — a badge nobody holds, a section no longer supervised in sufficient numbers, a household whose tariff has become wrong. Nothing on it is stored and nothing is ever acknowledged: a point disappears because it stopped being true, never because somebody clicked. If your module can answer a question of that shape, it contributes one.

```php
class MyAttentionProvider implements \Core\Attention\AttentionPointProvider
{
    public function sourceLabel(): string
    {
        return 'Cotisations'; // shown as the chip above each of your points
    }

    /** @return \Core\Attention\AttentionPoint[] */
    public function collect(int $scoutYearId): array
    {
        return [new \Core\Attention\AttentionPoint(
            title: '6 foyers portent une catégorie tarifaire devenue fausse',
            why: 'Écart estimé de 87,75 € sur la prochaine facture de la fédération.',
            actionLabel: 'Ouvrir la justesse des tarifs',
            actionUrl: '/admin/fees/tarifs',
            dueDate: null,                 // optional: renders "dans N jours" and sorts to the top
        )];
    }
}
```

Wire it in the composition root's own block for your module, by appending to `$attentionProviders` — the same registry shape as `$fileOwnershipCheckers`; the service is built once every module block has run.

Three rules, and the first is why this is not `DeskImportListener`:

- **It is called when the page is displayed, not during the import, and its exceptions are caught.** `DeskImportListener` runs inside the import transaction and a listener that throws rolls the whole import back — right for reconciling derived state, catastrophic here. A module that is merely *wrong about* the unit must never be able to stop an import or break a page. A provider that throws is listed on the page as unable to contribute; every other provider still renders.
- **Stay bounded.** The page is opened on demand and every provider runs on every display. Aggregate queries only — a provider that decrypts the whole roster each time will make the page unusable, slowly, as the unit grows.
- **Most modules have nothing to contribute, and that is the normal case.** Do not implement this "for consistency": an empty implementation is dead code a reviewer cannot tell apart from "not done yet". `DeskImportListener` has existed for a long time and one module out of twenty implements it. The question to ask when creating a module is *"does this module have an attention point to report?"* — and the answer is usually no.

Each point carries four things, and they are the four a reader needs: what is wrong, why it matters, what to do about it, and — when there is one — by when. Write `why` as the consequence, never a restatement of the title.

## Declaring your sub-processors (`Core\Module\SubProcessorProvider`)

If your module's configuration can engage an external data processor — an
object-storage provider, an AI provider, any third party the unit's data
reaches — implement `Core\Module\SubProcessorProvider` so the privacy
notice names it among the recipients — and, when it may leave the European
Economic Area, in the transfers paragraph — without core ever reading your
tables. The AI generation of the page reads the same list:

```php
class MyStorageSubProcessorService implements \Core\Module\SubProcessorProvider
{
    /** @return list<\Core\Module\SubProcessorView> */
    public function getSubProcessors(): array
    {
        // Inspect the REAL configuration: a potential sub-processor that
        // nothing is configured to reach is NOT a sub-processor, and the
        // empty list is the ordinary answer.
        return [new \Core\Module\SubProcessorView(
            \Core\Module\SubProcessorView::CATEGORY_MEDIA_STORAGE,
            'Hetzner Object Storage (Allemagne/Finlande, UE)',   // name + location, in French
            'Hébergement des photos et vidéos de la galerie',
            transfersOutsideEea: false   // every region inside the EEA
        )];
    }
}
```

- **Dynamic, always.** Answer what is effectively active right now — the
  S3 provider actually configured, the AI provider actually enabled and
  its assigned models — with its data location worded for the RGPD
  document. Declaring a merely *possible* processor would make the
  document claim a data flow that does not exist.
- **`transfersOutsideEea` defaults to `true`.** Pass `false` only for a
  processor whose every region is inside the European Economic Area
  (Hetzner, Scaleway, OVHcloud, Mistral). A processor you cannot place is
  presumed outside: the notice then says too much rather than too little,
  and its transfers paragraph is deduced from this flag alone.
- `category` comes from the closed `SubProcessorView::CATEGORY_*`
  vocabulary, because the generation prompt has to branch on it — the
  same "small set of constants core declares" rule as the member-page
  views below. A new kind of processor means adding a constant, a product
  decision rather than a free string.
- The implementation lives in your module's `Service\`, not its `Api\`
  (the interface is core's — §7.4). Wire it in the composition root,
  inside your module's own block:
  `$rgpdContentService->addSubProcessorProvider(new MyStorageSubProcessorService(...));`
- Two shipped examples: `Modules\Gallery\Service\GalleryStorageSubProcessorService`
  (one view per configured S3 provider, none for local storage) and
  `Modules\LlmConnector\Service\LlmSubProcessorService` (the active AI
  provider and its assigned models, none when unconfigured).
- This complements — never replaces — AGENTS.md § RGPD — documenting what
  the site processes: the flow is also explained, once, in your module's
  `PRIVACY.md`. The core declares its own processors the same way
  (`Core\Privacy\Notice\CoreSubProcessors`: the host, the mail relays, the
  remote copy of the backups).

## Declaring your processing (`Core\Privacy`) — « Déclarer ses traitements »

Every module that holds a person's data answers four questions for the
core, through two interfaces of `Core\Privacy` (chantier #1672, decision D4
of `docs/privacy/inventory.md`): **what it processes and why** (for the
privacy notice), **what it holds on one person** (for an access request),
and **what erasing that person would do, then doing it** (for an erasure
request and for the retention purge). The core never reads your tables;
you never resolve who a person is.

Declare the two classes in `module.json` — nothing else wires them:

```json
"privacy": {
    "declarations": "Modules\\MyModule\\Privacy\\MyModuleProcessingDeclarations",
    "data_provider": "Modules\\MyModule\\Privacy\\MyModulePersonalDataProvider"
}
```

The core instantiates each with `new $class($taskContext)` — the
scheduler's `Core\Scheduler\TaskContext`, the same object under cron and on
a page — so the constructor takes that context as its only required
argument and builds its repositories from `$context->connection`,
`$context->encryption`, `$context->settings`, `$context->storagePath`.

**`ProcessingDeclarationProvider`** — asked only while the module is
enabled. `processingDeclarations()` returns a non-empty
`list<ProcessingDeclaration>` (anything else is reported as a failure of
the module, not shown), one per purpose, written **in French for the person reading the notice**:
name, purpose, `DataSubjectCategory`s, data categories, source, recipients,
`LegalBasis`(es) and a `RetentionRule`. Each one opens with a key: a
snake_case English identifier, unique within the module and at most 64
characters (`ProcessingDeclaration::KEY_MAX_LENGTH`, the width of the
register's `processing_key` column — a longer one is refused when the
declaration is built). The register hangs the unit's complements on it, so
it never changes once shipped. Static: a declaration describes what
the code does, never what the current configuration happens to enable.
Sub-processors stay with `SubProcessorProvider` (above). `privacyDocument()`
names the module's `modules/<id>/PRIVACY.md`, or null when there is nothing
to tell beyond the declarations.

**The notice is short, and it is not where you explain.** The public page
(`Core\Privacy\Notice\PrivacyNotice`, rendered by
`RgpdContentService::getDefaultContent()`) is a template filled from these
declarations, the active modules and the real sub-processors; it stays
under 1 500 words with every module active (`PrivacyNoticeTest` guards it)
and links to `docs/privacy/README.md` at the installed version for the
detail. The why and the how of your processing go in your module's
`PRIVACY.md`, in French, for anybody who follows that link. A line of the
notice proper to a module appears only while the module is enabled; add
one only for a new category of data, purpose, legal basis or recipient.

**The rule, as AGENTS.md states it** (§ RGPD — documenting what the site
processes): the declaration is mandatory, the `PRIVACY.md` comes when there
is something to explain, the notice changes only for a new category. The
tests hold each part:

- `Tests\Architecture\ModulesHoldingPersonalDataAnswerTheRgpdContractTest`
  fails a module whose schema holds a person without a `data_provider`, or
  with a `data_provider` and no `declarations`;
- `PrivacyNoticeTest` keeps the notice under 1 500 words, and reads it
  against every module's declarations: each displayed duration comes from
  one, each declared legal basis appears on the purpose line that covers
  the declaration, each declared recipient is among the notice's
  recipients. A new declaration names its purpose line in the test's
  `PURPOSE_OF`; one whose basis or recipient the notice does not know
  fails there — that is the signal of a new category. A recipient that is only a new wording of a
  known kind (« les animateurs de la section » is staff) is classified in
  the test's `RECIPIENT_KINDS`, not given a line of its own.

```php
new ProcessingDeclaration(
    'bookings',
    'Locations du local',
    'Louer le local et suivre la location jusqu\'à son paiement.',
    [DataSubjectCategory::ThirdParty],
    ['Nom et coordonnées du locataire', 'Montants et paiements'],
    'Le locataire, via le formulaire de réservation',
    ['Le Staff d\'unité'],
    [LegalBasis::Contract],
    RetentionRule::fromSetting('rental_retention_months', 18, RetentionUnit::Months,
        '{duration} après la fin de la location.')
);
```

A `RetentionRule` says what is really applied: `fromSetting()` names the
setting your purge reads (read in your module's scope; a value that is not
a positive integer falls back on the default, never on zero; leading
zeros are read the way an `(int)` cast reads them), `fixed()` a
duration the code holds, `described()` a sentence without one. Pass
`enforced: false` while nothing deletes the data yet — the notice then
does not read it as a promise kept.

**`PersonalDataProvider`** — asked of **every module on disk, enabled or
not, shown on this installation or not**: disabling a module hides its
pages, not the data it already holds. So it must answer without any other
module's capability, without the module's settings being registered, and
without its menu.

- `moduleId()` — your manifest id; a mismatch is reported, not trusted.
- `export(PrivacySubject)` — a `PersonalDataExport` of French
  `PersonalDataBlock`s (one per kind of record, decrypted, labelled for the
  person) and the `PersonalFile`s to attach (paths relative to the storage
  root). An empty export is the normal answer of most modules for most
  people.
- `erasurePreview(PrivacySubject, ErasureContext)` — **writes nothing**.
  One `ErasurePreviewLine` per kind of row: `Delete`, `Anonymise` (what is
  kept, stripped of the person) or `Keep` — a `Keep` line always says
  why (« obligation comptable ») and, when there is one, until when
  (`keptUntil`). A count may be null when it cannot be known (« ce fichier
  peut vous mentionner »). Name in `deletedReferences` the
  `BusinessReference`s of your records that the erasure deletes
  (`new BusinessReference('rental', $booking->reference)` — the consumer id
  and reference under which `inbound_mail` files a message): a module whose
  rows hang off them finds them in `$context->deletedReferencesOf(...)` —
  the core runs the previews in rounds until those references stop
  growing — however long the chain, up to a safety stop of
  `PrivacyOrchestrator::MAX_ROUNDS` — so the order of the modules does not
  matter.
- `erase(PrivacySubject, ErasurePlan, ErasureContext)` — executes **only**
  what `$plan->covers($key)` allows (a line the person approving was
  shown, and not a `Keep`), inside the core's transaction: **never commit,
  never delete a file** — return the `PersonalFile`s in the
  `ErasureResult`, the core removes them after the commit. Throw rather
  than half-erase; the whole erasure then rolls back. If a row you delete
  takes other kinds of rows with it by `ON DELETE CASCADE`, refuse a plan
  that approves the parent without those kinds — they would disappear
  unapproved (`CorePersonalDataProvider::assertParentsGoWhole()`).

**Look the person up only by what `PrivacySubject` carries**: every member
id (records merged into the person included), their account ids, their
normalised e-mail addresses and their name + birth date keys
(`Core\Member\NameDobKey`). Your table indexes addresses under its own
blind-index purpose: derive yours with
`$subject->emailBlindIndexes($context->encryption, 'my_purpose')`. Never
build a `PrivacySubject`, an `ErasurePlan`, nor call another provider or
the orchestrator — `Tests\Architecture\PrivacyContractIsKeptTest` fails on
a module that does.

**Optionally, `Core\Privacy\RetentionActivity`** (issue #2103): when your
tables record something the person is still doing — a registration
request in progress, for example — implement `isActiveSince()` on the
same provider class, and the core's retention purge leaves the person
alone while it answers true. It is asked when a pass selects the person
and again inside their erasure's transaction; it reads, never writes, and
an exception keeps the person rather than erasing them, and is journaled
once per pass as `privacy_retention_activity_failed` (your module's id and
the exception's class, nothing else), so a crash is not mistaken for
activity.

**A family's address finds more than the person** (maintainer decision of
5 December 2026). The address Desk gives a child is usually a parent's, and
one mailbox serves the whole family. So a row you find **by an address
alone** is erased only when it can be nobody else's:

- it is the address holder's by nature — a renter's booking, the sender of
  a mail, a camp-site contact, a support ticket's contact, a list contact
  known by that address and nothing else, a form response or a
  registration request for **no member**: delete it as usual;
- it is tied to **another member** — a brother's registration request
  (`linked_member_id`), a form response sent for a sister's member year, a
  mailing that tracks only a brother's mail, the household a fee check set
  aside where a sibling also lives: **never erase it**. Count it on a line
  of its own built with `ErasurePreviewLine::toCheckByHand($key, $label,
  $count)` — a `Keep` line with the fixed reason « À vérifier à la main… »
  — and leave it in `erase()`. The superadmin reads it and decides by hand.

What is reached through the person's own member ids or account ids is
theirs and goes. `Modules\Registration\Privacy\`, `Modules\Fees\Privacy\`,
`Modules\News\Privacy\` and `Modules\MassMail\Privacy\` apply the rule;
each has a test where a sibling sharing the address keeps their row.

A provider that throws, a class that does not exist, fails to load or does
not implement its interface, a constructor or a `moduleId()` that fails, an
unreadable manifest, a subject one of whose years — or whose account's
address — did not decrypt: each is
**reported** in the core's report as « ce module n'a pas pu répondre », and
an incomplete report is never executed. Nothing is skipped in silence.

The core's own implementation is the example to read:
`Core\Privacy\CoreProvider\CorePersonalDataProvider` (members, their years,
badges and section totems, accounts and their notification choices,
addresses, photos — replaced ones included —, private documents, staff
notes, notifications, sign-in and mail traces) and
`CoreProcessingDeclarations`. Among the modules,
`Modules\Fees\Privacy\` is the short one and `Modules\Groups\Privacy\` the
one with a cascade to defuse.

**Things the core deletes after you.** The core's provider runs last: it
deletes the member's own `files`, then their `member_years`, then the
`members` row. A column of yours that points at `members` **without** a
cascade blocks that delete — let go of the member in `erase()` (delete the
row, or set the column to NULL where the row must survive; a NOT NULL
column then becomes nullable in `schema.sql`). A column **with** a
cascade can be worse: `ON DELETE CASCADE` on a « created by » takes
everyone else's rows with it — set it to NULL first. Count what a cascade
takes along on a line of its own, so the person approving sees it.

**Helpers.** `Core\Privacy\PrivacyRows` runs your queries over the
subject's id list (`{in}` in the SQL, an empty list answers 0 or [] without
a query) and decrypts without failing (« (illisible) ») — fine for a value
shown in a copy, never for a value you must look for: when an erasure
scrubs something by value (a name in a history), a value that does not
decrypt must make your preview **throw**, so the report is incomplete and
never executed, rather than leave it behind in silence (`Modules\Camps\Privacy\`).

**What never goes into a copy.** Free text the staff wrote about a person
(a remark, a note, a reason) is said to exist — « oui » / « non », a date —
never copied, and is best not even read (`SELECT … IS NOT NULL`); nor is
anybody's signature image. A row that owns files is erased with them, and
a plan approving one without the other is refused before the first
delete. Test with
`Tests\Support\Privacy\ModulePrivacyTestCase` — database-backed, so the
tests run on MariaDB/MySQL and *skip* without one: it checks a declaration
is complete, builds members, merges, accounts and files, and erases exactly
what a preview showed; erase with the core's provider afterwards to prove
nothing of yours blocks the member's deletion. `eraseAsPreviewed()` takes
an `ErasureContext` as third argument when the test needs the references
another module deletes (`self::erasureContext()->withDeletedReferences([...])`).

**Files.** A file of yours with a `files` row: delete the row in `erase()`
— it is a row of the transaction — and return the file in the
`ErasureResult`; the bytes go after the commit. A file with no row (a
cache, a thumbnail derived from a photo) is returned the same way, by its
path relative to the storage root: `Modules\Trombinoscope\Privacy\` empties
its PDF cache like this, `Modules\Rental\Privacy\` adds a photo's
derivatives. A file several of your records share goes only with the last
of them (`Modules\InboundMail\Privacy\`).

**Holding nobody.** A module that processes data without keeping any of a
person (`llm_connector` hands text to an AI provider, `usage_stats` counts
pages) declares only `"declarations"` in its `privacy` block.
`Tests\Architecture\ModulesHoldingPersonalDataAnswerTheRgpdContractTest`
reads every `schema.sql`: a module with an encrypted column, a key to
`members`, `member_years` or `user_accounts`, or a column named like a
reference to them (`*_member_id`, `*_account_id`, `created_by`…) must name
a `data_provider` — or be listed there, with the reason it needs none. A
module whose schema holds nobody is listed too, so a new one has to place
itself.

## Filling a block on a member's page (`Core\Module\…Provider`)

Two core pages consolidate what the site knows about one person — a member's own page (`/members/{id}`) and the Staff d'Unité's page for them (`/admin/members/{id}`). Neither knows anything about your module. Each block they can show comes from a small interface core declares (ARCHITECTURE.md §7.4), which your module optionally implements; the composition root injects it **nullable**, so a disabled module means the block is not built at all — never an error, never an empty card.

The ones that exist today:

| Interface | Answers | Shown on |
|---|---|---|
| `Core\Module\FormationPathProvider` | where this animateur is in their training | the member's own page, self only |
| `Core\Module\MemberPaymentProvider` | `getOpenPayments()` — what is still owed | both pages |
| `Core\Module\MemberPaymentProvider` | `getSettledPayments()` — what is over, capped at `SETTLED_LIMIT`, most recent first | the admin page only |
| `Core\Module\MemberRegistrationOriginProvider` | which registration request this member came from | the admin page only |
| `Core\Module\MemberCampStayProvider` | which stays this member's sections went on, capped at `LIMIT` | the admin page only |
| `Core\Module\MemberDiscussionGroupProvider` | which discussion groups this member belongs to | the admin page only |
| `Core\Module\SectionResponsableProvider` | who runs this member's section | the member's own page |

Before writing a new one, check whether one of these already asks your question. The shape to copy, when none does:

```php
interface MyThingProvider
{
    public function getMyThing(int $memberId): ?MyThingView;   // or list<MyThingView>
}
```

- **One interface per module, one question per method.** Resist a generic "tell me everything about this member" hook: it becomes exactly the coupling point §7.4 exists to prevent, and the first module with nothing to say still has to implement it. `MemberPaymentProvider` carries two methods, and that is a deliberate exception with a reason: open and settled receivables are two genuinely different questions, and widening `getOpenPayments()` with a flag would have rippled through callers — the member's own page and the homepage band — that asked for nothing.
- **The identifier is a `members.id`**, the persistent identity, never `member_years.id`. A debt does not expire when the scout year turns, and a registration request produced a person rather than one year's row.
- **A read DTO beside the interface**, `public readonly` properties and no logic. Return `?XxxView` for one object, `list<XxxView>` for a collection, never an improvised associative array.
- **Presentation-ready, in the module's own words.** Core owns the template but not the domain: hand over a label and an amount in cents, not your internal vocabulary. The exception is anything core has to *branch* on — a status that picks a badge colour — which is a small set of constants core declares, and your module maps onto.
- **Say what `null` means** in the docblock: module absent, or no data. And treat "no data" as the ordinary case — most members owe nothing and came from no request, so the page draws nothing rather than « aucune donnée ».
- **Say what your answer INFERS, when it infers anything.** `MemberCampStayProvider` is the example: nothing records a camp's participants one by one, so "went on" means "their section went, in a year they were in it". Write that in the interface's docblock. A hook that quietly claims more than the tables hold is the kind of wrong nobody catches, because the page looks right.
- **The hook decides nothing about who may look.** The page has already answered that. A provider that re-derived its own audience would be a second answer waiting to disagree with the router's.
- **The implementation lives in your module's `Service\`, not its `Api\`.** `Api\` is where a module *publishes* an interface of its own for others to consume (§7.5); here the interface is core's and you are implementing it (§7.4). Wiring it is ONE line in your module's own `if ($isEnabled('my_module'))` block: `$moduleHooks->register(TheHookInterface::class, $yourService);` — the consumer resolves it per request through `Core\Module\HookRegistry::getOptional()`, so there is no constructor argument to thread, no null-seed, and no controller re-registration. (Only a hook that takes SEVERAL contributors — menus, RGPD sub-processors, Desk-import listeners — uses its own dedicated registry instead.)

## Accessing core services

Module controllers receive whatever services they need via constructor injection — there is no fixed list. The composition root (`public/index.php`) is where every controller is actually built and registered: inside the module's `if (in_array('my_module', $moduleManager->getEnabledModuleIds(), true)) { ... }` block, construct the module's repositories/services (passing `$pdo`/`$connection`, `$encryptionService`, `$mailService`, `$schedulerService`, `$sectionService`, or any other already-built core service the module needs), then `$frontController->registerController(MyModuleController::class, new MyModuleController($twig, ...))`. See any existing module block in `public/index.php` for the pattern.

## Scoping a file to your module's own access rule

A module that stores files whose access can't be expressed as a flat `role_min` — readable only by the members of the thing the file belongs to, say — doesn't get a second file route and never bypasses `Core\File\FileAccessGuard`. It plugs into the guard's generic ownership registry (`ARCHITECTURE.md` §8.3). Three steps:

**1. Implement `Core\File\FileOwnershipCheckerInterface`** in your module (e.g. `Modules\MyModule\Service\MyThingOwnershipChecker`):

```php
public function supports(string $ownerType): bool
{
    return $ownerType === 'my_module_thing';
}

public function isAllowed(int $ownerId, Role $currentRole, array $linkedMemberIds): bool
{
    // $ownerId is your own row's id; $linkedMemberIds are the persistent
    // members.id values the current session is linked to.
    return $this->repository->isReadableBy($ownerId, $linkedMemberIds);
}
```

Pick an `owner_type` value prefixed with your module id: the first checker whose `supports()` returns true wins, so two modules claiming the same string would make access depend on registration order. A checker is a pure decision function — never journal from it (`FileController::serve()` already journals denials and owner-scoped accesses) and never pass personal data through it.

**2. Store the pair when you create the file** — the last two parameters of `Core\File\FileRepository::create()`:

```php
$fileId = $fileRepository->create(
    $relativePath, $originalName, $mimeType, $sizeBytes,
    'identified',            // role_min: still the floor, always checked first
    'my_module', $createdBy, false, null,
    'my_module_thing',       // owner_type
    $thing->id               // owner_id
);
```

**3. Get wired in the composition root.** Inside your module's existing `if (in_array('my_module', $moduleManager->getEnabledModuleIds(), true))` block in `public/index.php`, append your checker to the shared array:

```php
$fileOwnershipCheckers[] = new \Modules\MyModule\Service\MyThingOwnershipChecker($myRepository);
```

`FileAccessGuard` is constructed after every module block, so appending there is enough — there is no setter to call and nothing else to register. Two consequences worth knowing: your files are denied to everyone while your module is disabled (the registry is fail-closed — no checker for an `owner_type` means no access, not free access), and your checker can only ever **narrow** access, never widen it, since `role_min` is enforced first and independently. There is no chief/admin bypass either: if you want staff to reach the file, grant it explicitly in your own `isAllowed()`.

**Optionally, rule on one file at a time.** If some files of an owner must stay out of reach of readers who may open the owner's other files — the groups module's images of a post moderation hid — also implement `Core\File\FileLevelAccessPolicyInterface`. `FileAccessGuard` asks `isFileAllowed()` with the file's id and the request's login, and only once your `isAllowed()` (or your reduced-rendition rule) has said yes, so it never repeats the owner-wide rule.

**Optionally, say whether a search engine may keep the file.** If some of your files are reachable by role yet not meant to be found — an unlisted document shared by its address, say — also implement `Core\File\FileIndexingPolicyInterface`:

```php
public function isIndexable(int $ownerId): bool
{
    return $this->repository->isPublic($ownerId);
}
```

`FileController` then adds `X-Robots-Tag: noindex` to the file's own response. Do it whenever a `noindex` elsewhere — on a page, or on a redirect that leads to the file — is what you were relying on: a search engine applies the indexing rule to the response it ENDS on, so a header on the redirect does not cover its target. Most modules need none of this, which is why it is a second interface rather than a method on the first: a file nobody anonymous can reach is already out of every index by `role_min` alone.

## Hard dependencies between modules (`requires`)

A module that genuinely cannot work at all without another one declares it in `module.json`:

```json
"requires": ["trombinoscope"]
```

This is the opposite of the optional dependency described in the next section — use it only when there is nothing to degrade to. If your module can still offer *something* without the other one, it has an optional dependency, not a hard one.

What `Core\Module\ModuleManager` does with it:

- **Loading**: on every request, a module is loaded only when every id in `requires` is present on disk, free of manifest validation errors, and enabled — recursively (a dependency that is itself unsatisfied satisfies nobody, and every module in a dependency cycle is treated as unsatisfiable). An unsatisfied module is simply not loaded: no routes, no settings, no menu entries, no task handlers, never a fatal error. The skip is journaled once when it starts (`module_requirements_unmet`) and once when it ends (`module_requirements_restored`) — not on every request — and `/config/modules` shows an attention point while it lasts. A dependency deleted from disk on a live site therefore degrades the dependent module to "not loaded" on the next request, and the site keeps working.
- **Activation**: `activate()` refuses, before running the module's schema migration, with a French message naming the missing module(s).
- **Deactivation**: `deactivate()` refuses while at least one enabled module requires the one being deactivated, naming those modules. Nothing is ever cascaded and no dependency is ever auto-enabled on the admin's behalf — the admin decides, in the order they choose, on `/config/modules`.
- **`enabled_by_default`**: a module with unmet requirements is not auto-activated; it is picked up on the first request where its requirements are satisfied.

The Modules configuration page shows each module's declared dependencies by name and disables the activation toggle while they are unmet.

Nothing about this lives in the database: `requires` is manifest-only, so removing the declaration is enough to remove the dependency.

## Optional dependencies between modules

A module may want to use a capability offered by another module — e.g. `finance` optionally calling `llm_connector` to suggest a receipt's amount/date — without ever hard-depending on it (the other module might be disabled, or not installed at all). This is the same pattern `ARCHITECTURE.md` §7.5 describes for core consuming a module's API, just with a module on both ends:

1. The providing module publishes a stable interface under its own `Api` namespace (e.g. `Modules\LlmConnector\Api\LlmConnectorInterface`) — never require the consuming module to know about the providing module's internal classes.
2. The consuming module's service takes that interface as a **nullable** constructor dependency (`private ?LlmConnectorInterface $llmConnector = null`).
3. Every code path that uses it checks availability first (e.g. `$this->llmConnector?->isAvailable()`) and degrades to "feature simply unavailable" — never an error — when it's `null` or reports unavailable.
4. The composition root (`public/index.php`) is the only place that checks `ModuleManager::getEnabledModuleIds()` and wires the concrete implementation in; it passes `null` when the providing module is disabled.

This keeps both modules independently activatable in any combination without either one breaking.

**The `Api\` namespace is strict** (ARCHITECTURE.md §7.5): interfaces, immutable value objects, and the module's user-facing exception when the contract can throw one — nothing else, and every type an `Api\` signature or `@throws` mentions must itself live in `Api\` or in core. A concrete service never goes there, even one another part of the codebase consumes: a core-hook implementation lives in `Service\` behind the core interface it implements. The one sanctioned concrete class is `Modules\Gallery\Api\DelegatedAlbumManagerFactory` — a factory that assembles the module's internals *for* the consumer — and it is a model to copy for that exact need, not a precedent for anything else.

## Letting another module contribute to yours (a mutable registry)

The third shape, after "core extended by a module" and "a module using another module's capability": a module whose own output another module **contributes to**. `calendar` renders a calendar and `rental` has occupancy that belongs on it; `inbound_mail` reads a mailbox and `rental` knows which of its bookings a message is about. Neither pair can be wired with a plain constructor dependency, because that would be a cycle.

The pattern (`ARCHITECTURE.md` §7.6), in the order you build it:

1. **The extended module publishes the contribution interface** under its own `Api` namespace, plus the value objects it exchanges — `Modules\Calendar\Api\VirtualEventProviderInterface` with `VirtualEvent` and `VirtualEventViewer`; `Modules\InboundMail\Api\MessageConsumerInterface` with `CandidateMessage` and `AnalysisResult`. **None of these ever names a contributing module.** If one did, disabling the contributor would break the extended module at autoload time rather than leaving it with one fewer source, and a test should assert that it does not.
2. **The extended module owns a mutable registry** (`Service\VirtualEventRegistry`, `Service\MessageConsumerRegistry`) and hands **the object** — never a snapshot of its contents — to its own controllers and services.
3. **The composition root creates the registry inside the extended module's block**, seeded `null` above it so the variable is defined whichever modules are enabled. The contributing module's block, which runs later in the straight-line script, guards on `!== null` and appends its provider. A contributor registered after the extended module's controllers were constructed still reaches them, which is exactly what breaks the cycle.

Three rules a contribution interface should impose, because the alternative fails quietly:

- **One call per window, never one per entity or per day.** A month view carries dozens of items and a feed hundreds.
- **Rights resolved once per generation**, handed in as one resolved viewer object rather than re-derived per item.
- **Build only what the viewer may see.** Put the privacy decision *before* serialisation, in separate builders rather than one builder with a flag — a field that is never constructed cannot leak through a template, a JSON payload or an ICS line.

And two rules for the registry itself: **swallow a contributor's exception** (one module in trouble must not take the extended module down) and **deduplicate on a stable, contributor-owned identifier** rather than a generated one, so the same underlying thing reaching a reader twice is one item.

Test both directions of disabling. The contributor must degrade to "feature not offered", and the extended module must work with an empty registry — including producing a valid, complete output rather than a truncated one.

### The calendar's two extension points, and the calendar API for pickers

`calendar` publishes two contribution interfaces, and they answer different
questions:

- **`VirtualEventProviderInterface`** — your module *makes* events the
  calendar renders (a rental booking, an on-call duty). They appear on the
  pages and in every feed, reduced to what each viewer may see.
- **`EventDescriptionEnricherInterface`** — your module adds lines to the
  description of an event that *already exists* in `calendar_events` (a
  carpool line under a weekend). Register into
  `$calendarDescriptionEnrichers` (a `Service\EventDescriptionEnricherRegistry`,
  `null` when `calendar` is off). **Only the personal ICS feed reads it** —
  never a calendar's own feed nor the whole-unit feed, which have no
  identified reader. Plain text, no phone number: it lands in Google or
  iCloud.

To let a user *pick* an event, read `CalendarEventLookupInterface`:
`searchUpcomingEvents($query, $role, $limit)` searches title, calendar name
and section name of upcoming events the role may see, and every
`EventSummary` carries `location`, `sectionId` and `sectionName`. Pair it
with `partials/search_picker.html.twig` and `Core\View\SearchPickerResult`.

## Storing media in a gallery album you own (`Modules\Gallery\Api`)

A module that needs to store photos or videos should not build its own upload, thumbnail, storage-backend and retention machinery — the `gallery` module already has all of it, and its `Api` namespace exposes it as a **delegated album**: a real gallery album that belongs to your module, never listed in the gallery's own pages, whose access rule is entirely yours.

```php
$albumId = $this->delegatedAlbumManager->ensureAlbum('my_module_thing', $thingId, 'Titre', $scoutYearId, $accountId);
$media   = $this->delegatedAlbumManager->addMedia($albumId, $uploadedFile, $accountId);   // $_FILES entry
$all     = $this->delegatedAlbumManager->listMedia($albumId);                              // DelegatedMedia[]
$this->delegatedAlbumManager->deleteMedia($albumId, $mediaId);                             // row + stored objects
$this->delegatedAlbumManager->deleteAlbum($albumId);                                       // the whole album, ditto
$moved   = $this->delegatedAlbumManager->moveMedia('my_module_thing', $fromAlbumId, $toAlbumId); // merge two of yours
```

- **`gallery` is a hard dependency** for this (`"requires": ["gallery"]` — see the section above), because there is no meaningful degradation: a module whose whole feature is posting photos cannot "simply do without them".
- **Authorization is 100% yours.** `DelegatedAlbumManager` performs none: it assumes the caller already checked. You must register **two** checkers, and they must agree — `Core\File\FileOwnershipCheckerInterface` (ARCHITECTURE.md §8.3) so `/files/{id}` is gated, and `Modules\Gallery\Api\DelegatedAlbumAccessChecker` into gallery's own separate registry so the album's media are gated too. Registering only the first leaves the media reachable through gallery's own routes. When some media of the album must stay out of reach of readers who may open the rest — the groups module's images of a post moderation hid — the same checker also implements `Modules\Gallery\Api\DelegatedMediaAccessChecker`: gallery asks it for each media it serves, downloads or offers in the photo picker, after the album-wide rule has passed, with the request's login.
- `videoUploadAllowed()` exists so your composer can hide the video option proactively; `addMedia()` refuses one server-side regardless, so it is a UI hint and never the check.
- **From a scheduled task**, do not reassemble gallery's internals — `SchedulerRunner` gives your handler only a `TaskContext`, and gallery's constructors are none of your business. Use `Modules\Gallery\Api\DelegatedAlbumManagerFactory::fromTaskContext($context)`, which builds the manager on gallery's own side of the boundary. `Modules\Groups\Task\PurgeClosedGroupsHandler` is the worked example.
- **A retention purge must delete files, not just rows.** Your module's `ON DELETE CASCADE` cannot reach gallery's tables, let alone an S3 bucket: an orphaned object left behind after its owning row is gone is a retention failure. Delete media through the API **before** deleting the rows that point at them, so a crash halfway leaves a row the next run finds again rather than bytes nothing points at.

- **`moveMedia()` merges two albums you own** — for when the entities behind them merge. It re-parents every media and moves its renditions server-side (an S3 `CopyObject`, a filesystem copy), never re-uploading anything. It refuses, changing nothing, when either album is not yours, when both ids are the same album, or when the two sit on **different storage locations** — a rendition's bytes cannot cross backends without passing through PHP, and the location is resolved from the album, so a media left behind would be unservable the moment it landed. Do not work around that by moving rows yourself: a rendition's key embeds the album it was written under, and album deletion clears storage by prefix.

Core publishes `Core\Http\LinkPreviewFetcher` for Open Graph title/description/image of a user-supplied URL, and provides its one implementation itself (`Core\Http\LinkPreviewService`, built whatever modules are enabled). Take it as a nullable dependency and use it rather than fetching a URL yourself — `Core\Http\UrlMetadataFetcher` is the only place in this codebase allowed to make an outbound request to a member-supplied address, and it is hardened against SSRF in ways a second implementation would not be (SECURITY.md §17).

## Database

- Create a `schema.sql` in the module root with complete table definitions (not incremental migrations).
- Table names should be prefixed with the module id to avoid collisions (e.g., `calendar_events`).
- All table/column names in English, snake_case.
- Personal data fields must use `BLOB` type and be encrypted/decrypted via `EncryptionService`.
- Include a `scout_year_id` foreign key on member-related data tables.
- A module that stores confidential *files* (not just database fields) — receipts, private documents, anything that must never be readable directly off disk — should use `Core\File\EncryptedFileStorageService` (`store()`/`retrieve()`/`delete()`) instead of `UploadHandler`. It uses the same master key as `EncryptionService` and integrates transparently with `FileAccessGuard`/`/files/{id}` — the caller never handles decryption itself.
- **Editing a module's `schema.sql` is enough — no `version` bump is needed for it to take effect.** It used to be, and that was a rule nothing enforced: `ModuleManager` re-applied a module's schema only when the declared `version` exceeded the one in the registry, so editing `schema.sql` alone was silently a no-op on every already-enabled install, and produced real `Unknown column`/`PDOException` errors in production from changes that looked complete in review. The whole declared schema — `schema/core.sql` plus every `modules/*/schema.sql`, enabled or not — is now migrated as one set by whatever deploys the code (`Core\Database\SchemaFiles`, ARCHITECTURE.md §10).

  Bump the module `version` when **the module itself changes in a way its users should see**, or when **the new manifest stops declaring a setting the old one did** — that pruning is the one thing the version comparison still drives (`ModuleManager::pruneUndeclaredSettings()`). See AGENTS.md § Database, which is the source of truth for this.

### Timestamps: one clock, `Europe/Brussels`

**Every naive `DATETIME` in this database is Belgian local time, and both the PHP side and the database side are held to it.** The invariant has three parts, and a module author has to know all three:

1. **PHP runs on `Europe/Brussels`.** `Core\Config\AppClock::apply()` is the first thing `public/index.php`, `public/cron.php` and `tests/bootstrap.php` do. So `date('Y-m-d H:i:s')`, `new \DateTimeImmutable('now')`, `new \DateTimeImmutable('today')` and `'tomorrow 04:00'` all mean what a Belgian reader thinks they mean. (`bootstrap/bootstrap.php` is the standalone FTP installer, not the running app — it has nothing to do with this.)
2. **The MySQL session agrees.** `Core\Database\Connection::getPdo()` executes `SET time_zone = '<PHP's current numeric offset>'` on every connection it opens, so `NOW()` and a column's `DEFAULT CURRENT_TIMESTAMP` land on the same clock as PHP. A *numeric* offset deliberately, not `'Europe/Brussels'`: the named form needs the server's `mysql.time_zone*` tables, which shared hosting routinely does not load, and would fail the connection outright.
3. **SQLite cannot join in, so PHP writes the timestamp.** The in-memory SQLite database the test suite runs on (`Tests\DatabaseTestHelper`) has no session timezone and its `CURRENT_TIMESTAMP` is UTC, full stop. **Any column whose value is ever compared against a PHP-computed instant is therefore written from PHP** — bound as a parameter, never left to the column default and never `NOW()` in the SQL. Keep the `DEFAULT CURRENT_TIMESTAMP` in `schema.sql` as a safety net for hand-written SQL; just don't rely on it.

What that means when you write a module:

- **Do** compute both ends of any window in PHP: `$since = (new \DateTimeImmutable('-10 minutes'))->format('Y-m-d H:i:s');` compared against a `created_at` your own `INSERT` supplied. Every rate limiter in the tree is built this way — `Core\Security\HumanCheck\HumanCheckRateLimitRepository` is the reference shape.
- **Do** render with `|date_fr`, `|datetime_fr`, `|french_date`, `|relative_date`. They read a stored value under the default timezone and print it as-is, which is now already correct — no conversion at render time.
- **Don't** write `gmdate()`, and don't parse a stored value with `new \DateTimeZone('UTC')`. Both used to be right, back when the whole application ran on UTC; both are now off by an hour or two. If you need a value that cannot drift when a caller changes the ambient timezone underneath you, name the zone explicitly with `AppClock::zone()` / `AppClock::now()` — `Modules\Groups\Support\Timestamps` is the worked example, and the module's edit-window tests exist to keep it honest.
- **Don't** seed a test fixture with SQL time (`datetime('now', '-1 minute')`, `NOW()`) and then assert against a PHP-computed instant. That compares two clocks and passes or fails by accident; write the fixture the way the repository under test writes it.
- **Don't** round-trip a date through a Unix timestamp when a library will read it back as UTC. `ExcelDate::PHPToExcel(strtotime('2015-03-21'))` produced 2015-03-20 the moment PHP stopped running on UTC; pass a `DateTimeInterface` instead, which is read by its calendar components (`Core\Member\Export\MemberExportService`).
- Timestamps that leave the installation — an API payload, an `.ics` file, a support package — stay explicit UTC/ISO-8601 and convert at the boundary. That is a serialisation format, not storage.

Example `schema.sql`:

```sql
CREATE TABLE IF NOT EXISTS calendar_events (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    scout_year_id INT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    event_date DATE NOT NULL,
    description TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (scout_year_id) REFERENCES scout_years(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

## Settings

- Declared in `module.json` under the `settings` section.
- Registered automatically when the module is activated.
- Appear in the Paramètres page, grouped by module.
- Access in code: `$settingService->get('default_view', 'calendar')`.
- Access in Twig: `{{ param('default_view', 'calendar') }}`.

### The `secret` type

`"type": "secret"` marks a setting whose **value** must never be displayed or exported: it is filtered out of the Paramètres page entirely, and the support package's `configuration-parameters.xlsx` writes `[REDACTED]` in its place while keeping the key and label visible (ARCHITECTURE.md §8.48). Everything else behaves like `text`.

Reach for it only when a credential genuinely has to live in `settings`. The established pattern for a module credential is an encrypted `BLOB` column in the module's own table (`Core\Security\EncryptionService`, decrypted only in the Repository) — `llm_providers.api_key` and the SOS telephony credentials both do this, and neither is ever read by the support package because neither is in `settings`. `secret` is the safety net for the case where that isn't practical, not a reason to stop using encrypted columns. The one setting carrying it today holds a hash, not a credential: `support_triage_token_hash` in `support_dashboard` (ARCHITECTURE.md §8.49sexies), where the type keeps a value that *reads* like a credential off every screen and out of every archive.

### `"editable": false` — a setting with its own dedicated UI

`"editable": false` (optional, default `true`) keeps a setting out of Configuration > Paramètres' editable-row list entirely. The setting is still registered, still readable with `$settingService->get()`, and still writable — but only through `SettingService::setInternal()`, which bypasses the `editable` guard on purpose; plain `set()` throws.

Use it when the setting has consequences a plain text field cannot explain, and a page of its own that does. `test_tools`' mail-capture switch is the case it exists for (ARCHITECTURE.md §8.63): armed, no e-mail leaves the server at all, so the switch belongs next to the warning that says so and the list of what was captured, not in a list of options. Like `visible_when`, the field is typed strictly — `"editable": "false"` is a load-time error rather than a truthy string.

## Cookies

- Declared in `module.json` under the `cookies` section.
- Automatically appear in the consent banner and the preferences page (the RGPD page only links to the preferences page).
- Before setting a cookie: always check `$cookieConsentService->isAllowed('functional')`.

## Scheduled tasks

- Declared in `module.json` under the `scheduled_tasks` section.
- The `handler` field is a fully qualified class name implementing `Core\Scheduler\TaskHandlerInterface`.
- The handler receives `array $payload` and `Core\Scheduler\TaskContext $context`.
- `TaskContext` provides: `$context->connection`, `$context->encryption`, `$context->mailService`, `$context->journal`, `$context->settings`, `$context->userAccounts`, `$context->storagePath` (root of `storage/`, for handlers that need `Core\File\EncryptedFileStorageService` or similar file access), `$context->notifications` (`?Core\Notification\NotificationService` — see the Notifications section below for `dispatch()`).
- **Another module's capability is a `getOptional()` call, never a construction.** A handler that needs what another module publishes asks `$context->getOptional(\Modules\LlmConnector\Api\LlmConnectorInterface::class)` and treats `null` — module absent, disabled, or the capability never registered — exactly like a nullable constructor dependency on the HTTP path: the feature is simply unavailable (ARCHITECTURE.md §7.5, applied to the scheduled path). Never `new` another module's repositories or services from the PDO: those classes stop existing the moment the module is removed from an install, and building them skips the enablement check the HTTP path guarantees. The available capabilities are the `Api\` interfaces registered in `public/scheduler-bootstrap.php` (shared by both entry points); a module publishing a new `Api\` capability that a task handler should reach registers its factory there. `$context->isModuleEnabled('module_id')` answers the bare enablement question when there is no capability to fetch — never query `module_registry` yourself.

Example handler:

```php
<?php

declare(strict_types=1);

namespace Modules\Calendar\Task;

use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;

class SendRemindersHandler implements TaskHandlerInterface
{
    public function handle(array $payload, TaskContext $context): void
    {
        // Use $context->mailService to send reminders
        // Use $context->journal to log the action
    }
}
```

Schedule a task from a service:

```php
$schedulerService->schedule('calendar', 'send_reminders', $runAt, ['event_id' => 42]);
```

## Notifications

- Declared in `module.json` under the `notifications` section — every type a module can send must be declared there before it can be dispatched (an undeclared `type_id` throws).
- Declared types are aggregated with core's own (`Core\Notification\NotificationRegistry`) into a single registry, exposed on the member-facing preferences page (grouped by `group`) and used to validate every `dispatch()` call.
- Send a notification from a service or controller — never in-request for push (see below), but the call itself is the same either way:

```php
$notificationService->dispatch(
    'calendar.event_published',
    [
        ['userAccountId' => 12, 'memberId' => null],
        ['userAccountId' => 13, 'memberId' => null],
    ],
    [
        'title' => 'Nouvelle activité',
        'body' => $event->title,
        'url' => '/calendar',
    ],
    $actorUserAccountId // optional — the acting user never gets a push for their own action, but still sees the row in their own centre
);
```

- `dispatch()` re-checks each recipient's *current* role against the type's `role_min` — for a type whose audience really is "everyone with role X" (the calendar's and the gallery's are), pass every plausible candidate (e.g. every account id via `UserAccountRepository::findAllIds()`) and let it filter, rather than pre-filtering yourself.
- **`role_min` is a floor, never an audience.** If your type's real audience is a membership, an ownership or a subscription — anything narrower than a role — you must resolve it yourself and pass only those recipients. `dispatch()` filters on role and nothing else, so handing it every account id for a type whose audience is "the members of this private group" would notify the entire site. `Modules\Groups\Service\GroupRecipientResolver` is the worked example: it reads membership group-first, resolves each member to an account through the blind index that already backs login (`member_years.email_blind_index` plus any currently-`valid` `member_emails` row — never a new lookup, and no address decrypted on the way), and **deduplicates by `userAccountId`**, because one account linked to several members of the same group must be told once, not once per child.
- **Say who the notification is for — a member, an account or an address — and resolve it that way** (issue #2015, ARCHITECTURE.md §8.24). For a *member* (a manager, an animateur, a treasurer, a chef, somebody mentioned), every account of theirs is told: `Core\Member\MemberAccountResolver::accountIdsForMembers()` (Desk address and each confirmed secondary address, each account once), `SectionAccountRepository::cadreAccountIds()` for the unit's cadres and super-administrators, `accountIdsLinkedToSections()` for a section's audience. For an *account* (the author of what was reacted to, a moderator), that account alone, never the other logins of its member. For an *address* (a bounce), the account of that exact address. Never match `member_years.email_blind_index` to `user_accounts` by hand, never keep a member's first account (`accountIdForMember()` answers « where their mail goes », not « who is told »), and never create an account to deliver. `Tests\Architecture\NotificationRecipientsResolveTheMemberTest` refuses a dispatching file that looks accounts up by address without resolving the member; a notification about one exact address is written down there with its reason.
- Resolve recipients **at dispatch time, never at event time**. Membership read when the post was written is stale by the time the notification goes out; someone who left in between must simply not be in the list, with nothing to invalidate.
- `$actorUserAccountId` only suppresses the actor's *push* — their in-app row is still written, which is right for "something happened in a group you follow" and wrong for a notification whose entire subject is that somebody else acted. For the latter, exclude the actor from the recipient list yourself.
- It always creates the in-app `notifications` row, even for a recipient whose `push`/`email` channel is off for that type.
- Push is never sent synchronously in the request that calls `dispatch()` — it schedules a `core/send_notifications` task (grouped by the recipient's quiet-hours-adjusted send time), which `Core\Notification\Task\SendNotificationsHandler` later batches out via Web Push. Never call anything push-related directly from a controller.
- Never pass personal data as the `title`/`body` beyond what the recipient is already meant to see — both are encrypted at rest, but the type `id` itself is what appears in the journal (`notification_sent`, one line per `dispatch()` with the number of accounts reached, never one per recipient), never the text.
- **Never quote content your module has hidden, refused or flagged.** A push payload lands on a lock screen, readable by whoever is holding the phone, and outlives the item it quotes — so a message that moderation has taken out of the page must not come back through a notification. Decide this in one place rather than at each call site (`Modules\Groups\Service\GroupNotificationService::excerptOf()`).
- **A notification a member can trigger repeatedly needs a debounce.** A reaction, a "like", anything one tap wide will otherwise produce one notification per tap: a post with twelve reactions becomes twelve entries and twelve buzzes for its author. Keep the timing in a small table of your own, keyed by item, and **never read core's `notifications` table** to work out what was already sent — that table is core's. Make the window a `SettingService` key rather than a constant, so "make it stop" has an answer that is not a code change.
- **A type nobody individually opted into needs `recipientsForType()`, not `findAllIds()`.** `dispatch()` always writes the in-app row (above), so handing it every account would put a row in the centre of somebody who had switched the type off. `NotificationService::recipientsForType('your.type')` returns exactly the accounts the type's `role_min` allows whose in-app channel resolves enabled for their own role and preferences — the recipient list for an announcement with no requester to answer (`Core\Maintenance\Task\InstallUpdateHandler` uses it for an update nobody asked for). It is not for a type whose audience is a membership or an ownership: that is still yours to resolve, per the `role_min` floor rule above.
- A handful of pre-existing, out-of-scope Maintenance task types (reset/restore) use the older, simpler `notify($userAccountId, $title, $body, $url)` instead — single recipient, immediate, no role/channel/quiet-hours resolution. The update handler still uses it for the one case it fits, a manual install answering its own requester, and `dispatch()` for everything else. New module types should use `dispatch()`.

## E-mails

Every automatic e-mail your module sends must be declared in `module.json` under the `emails` section. The declaration is aggregated with core's own (`Core\Mail\Template\EmailTemplateRegistry`) into one list — the inventory an administrator reads, and the source the renderer answers from once your sender is migrated onto it.

```json
"emails": [
  {
    "id": "calendar.multiday_event_reminder",
    "label": "Rappel d'évènement sur plusieurs jours",
    "description": "Envoyé au staff de la section quelques jours avant un évènement qui dure plus d'une journée.",
    "default_subject": "Rappel — {{ event_title }}",
    "template": "@calendar/email/multiday_event_reminder.html.twig",
    "editable": true,
    "variables": [
      { "name": "event_title", "label": "Titre de l'évènement", "example": "Week-end de section" },
      { "name": "start_date",  "label": "Date de début",        "example": "14 mars 2027" }
    ]
  }
]
```

- **`id` must be prefixed with your module id**, exactly like a notification type. Two modules can then never collide, and the page groups by module without parsing anything else. An unprefixed id is a load-time `ModuleException`.
- **`description` is required and is French prose saying *when* the e-mail goes out**, not what it contains. It is the only thing an administrator has to decide whether the e-mail they are about to reword is the one they meant.
- **`template` is the Twig file you ship**, under your module's Twig namespace (`@your_module/email/…`). It stays what is rendered as long as nobody has customised the e-mail. Ship the `.text.twig` twin beside it as before — multipart is mandatory (`SECURITY.md` §8).
- **`variables` are the placeholders an administrator may insert**, written `{{ name }}` and substituted as **plain strings** — the stored content is never evaluated as Twig. Give each a French `label` (the wording of the insertion button) and a realistic `example` (what the preview and the test send show). A `name` is a lowercase identifier; anything else is refused at load time.
- **Declare flat, substitutable values.** `{{ reference }}`, not `{{ booking.reference }}`: string substitution has no notion of an object, so a variable an administrator can insert has to be a value you can hand over as a string.
- **Never declare `site_name`.** The header, the footer, the closing formula and the unit's name belong to `email/base.html.twig`, which stays code and is not customisable.
- **A note the recipient must keep, whatever the wording, goes in the frame, not the template.** Pass `footer_note` (plain text) and optionally `footer_link` (a URL, shown as the address itself) in the context you render with: `email/base.html.twig` prints them under the signature, `email/signature.text.twig` does the same in the text half, and the renderer carries both into a customised e-mail's frame, so an administrator rewording the message cannot drop them. They are not declared variables and are never offered to the editor. `Modules\Rental\Service\RentalBookingMailService` is the worked example: every e-mail to a renter ends with the link to the version of the conditions they accepted (issue #494).
- **What the recipient has to do next goes in the frame too.** Pass `next_step` (one or two plain-text sentences), and optionally `next_step_link` (a URL) and `next_step_link_label`: `email/base.html.twig` and `email/signature.text.twig` end the message with an « Et maintenant ? » block before the signature, and `EmailTemplateRenderer` carries the three keys into a customised body's frame, so an administrator rewording the e-mail cannot drop it. Without `next_step`, nothing is added — rentals use it for every e-mail to the renter (#708, IT-15).
- **`editable` is optional and defaults to `true`.** Declare `false` for an authentication e-mail — anything carrying a login link, a password reset or an address confirmation. An administrator who broke one would shut somebody out with no way back in, and the refusal is enforced on the server, not merely by hiding a button.
- Declaring an e-mail changes nothing about how you send it: keep rendering your Twig and calling `MailService::send()`. The declaration is what puts it in the inventory.
- **A visible copy is `send(cc: …)`**, one address or a list, always passed by name (it is the last parameter). Never a second `send()` to the other address: the copy rides inside the one message, under the same DKIM signature, and survives the deferred queue with it (ARCHITECTURE.md §8.7). An invalid address refuses the **whole** message with a `MailException` and nothing leaves, so validate an address you let an administrator type at the moment it is saved, and decide what your e-mail does when the copy cannot be resolved at send time — `Modules\Registration\Service\FamilyEmailCopyService` sends without it and journals the gap, because a family's receipt must not be held to the unit's copy. A copy is not a correspondent the site vouches for: it never gets a bounce receipt, and a copy the relay refuses does not fail a message the recipient got — it is journaled as `mail_copy_refused` instead.

### Your shipped template IS the default wording

Configuration > E-mails seeds its editor with your shipped template's own `content` block, rendered with **each declared variable standing for itself** — `{{ member_names }}`, not « Camille Dupont ». That is what an administrator starts from, and it is why the two rules below are correctness rules rather than style ones. `Tests\Core\Mail\Template\ShippedEmailTemplateTest` fails the build on either.

1. **Everything the template renders comes from a declared variable.** Both halves are rendered under `strict_variables` with the declared names and nothing else, so a template reaching for anything you did not declare fails immediately. A template that walked `booking.renterName` while the manifest declared `reference` produced « Bonjour , du  au  » as the default wording an administrator was offered — and lost the renter's name and both dates the day anybody reworded it.
2. **Every declared variable appears in the shipped body.** A variable nobody can see in the default text is an insertion button for something the e-mail never said.

The one exception is content a customised body could never carry anyway — an image, typically. Write it `{{ x|default('') }}` (or `{% if x|default(false) %}`), which says "shipped only" out loud and keeps the strict render honest: `news.confirmation` does exactly that for its SEPA QR code, and declares `payment_summary` beside it so the amount, the IBAN and the structured communication survive into a reworded e-mail.

Two consequences worth knowing before you declare anything:

- **A list is not a variable.** Build it into one string, one item per line, and render it `{{ x|nl2br }}` in the HTML half — the renderer turns a value's line breaks into `<br>` when it substitutes into a customised body, so both paths agree. `retro.board_closed` (`board_content`) and `rental.practical_info` (`contacts`) are the worked examples.
- **An optional value is a whole sentence, not a fragment.** A customised body has no `{% if %}` to hide an empty variable behind, so `{{ hold_note }}` carries « Nous bloquons ces dates jusqu'au 12/03/2027, le temps de vous répondre. » or nothing at all — never a bare date that would leave « Nous bloquons ces dates jusqu'au . » in somebody's message.

### The house style of an e-mail

Every message the site sends should read as if the same person wrote it. The frame does part of that on its own — `email/base.html.twig` adds the closing formula (« Bien à vous », then the unit's name) and the footer to every e-mail, shipped or reworded, so **never sign off inside a template**. The rest is convention, and a new e-mail is expected to follow it:

```twig
{% extends 'email/base.html.twig' %}
{% block content %}
    <h2 style="margin:0 0 20px;font-size:20px;line-height:1.3;color:#212529;">Le titre</h2>
    <p style="margin:0 0 16px;">Bonjour {{ renter_name }},</p>
    <p style="margin:0 0 16px;">Ce qui vient de se passer, en une ou deux phrases.</p>
    <p style="margin:24px 0;text-align:center;">
        <a href="{{ some_url }}"
           style="display:inline-block;padding:12px 28px;background-color:#0d6efd;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:bold;">
            L'action attendue
        </a>
    </p>
    <p style="margin:0;font-size:13px;color:#6c757d;">La précision secondaire, ou pourquoi ce message arrive.</p>
{% endblock %}
```

Title, greeting, what happened, one call to action, one closing note — in that order, in French, vouvoyé, and without exclamation marks. The `.text.twig` twin says the same things in the same order, plain, and ends with `{% include 'email/signature.text.twig' %}`.

## Offline pages (`Core\Offline\OfflineWhitelist`)

A module can make some of its own GET pages available offline in the installed app (ARCHITECTURE.md §8.25) by declaring them under `module.json`'s `offline` section — same aggregation shape as `cookies`/`notifications`: core never names a module's page, the module declares it, `Core\Module\ModuleManager` registers it into the single shared `Core\Offline\OfflineWhitelist` while loading the module, and a disabled module's pages are never registered.

**The list is exact (#883).** A page on it is downloaded without being opened, kept fresh and served offline; a page off it is never cached, even after a visit. There are no patterns: an entry names either one fixed page, or a provider that names the exact pages for the person asking.

```json
"offline": [
  {
    "path": "/calendar",
    "label": "Calendrier",
    "role_min": "public"
  },
  {
    "provider": "Modules\\News\\Offline\\NewsOfflinePages",
    "prefix": "/news",
    "label": "Actualités",
    "role_min": "public"
  }
]
```

- Every entry has a `label` (French) and a `role_min` (same role list as routes — the minimum role a viewer must currently hold for the entry to be offered; re-checked every time the list is built).
- A **fixed page** is a `path` starting with a single `/`.
- A **provider** is a class implementing `Core\Offline\OfflinePageProvider` — `pagesFor(Role $role, ?string $email): list<string>` — and the `prefix` its pages live under: plain segments, no trailing slash (`/news`). A page it names outside that prefix is dropped. Register the instance from the module's block of `public/index.php`, the way its hooks are wired: `$offlinePageProviders->register(new \Modules\News\Offline\NewsOfflinePages($newsArticleService));` — `tests/Architecture/OfflinePageProvidersAreWiredTest` fails while a declared provider is not registered. Name exactly the pages to hold, never a page that only some readers may open: `Modules\News\Offline\NewsOfflinePages` names the list and the articles of its first page, as this role sees them, and never `/news/manage`.
- `last`: optional boolean. `true` downloads the entry after every other page and its images — what the core's help uses.
- `match` and `prefetch` no longer exist and are refused by name: an entry on the list is always downloaded, and nothing is matched by pattern.
- **Images come by themselves.** The service worker reads the images of every page it stores — `/files/{id}/thumb|md` in a `src`, a `srcset` or a `url(…)` — and downloads them. Render your images through `member_photo()`/`section_photo()`/`editable_image()` or `file_url(id, 'thumb'|'md')` (§8.39); an original `/files/{id}` is never cached.
- A page on the list gets an `ETag` (a fixed path, or anything under a provider's prefix), so the daily refresh can be answered « 304 non modifié ».
- **Only declare a page that is actually safe to keep offline.** A module never needs the core's permission to add one, so its author applies the judgment ARCHITECTURE.md §8.25 applies to core pages: never a page carrying financial data, private documents, or content meant for one recipient only (mass-mail bodies, anything owner-scoped via `Core\File\FileAccessGuard`), and never a discussion. If in doubt, don't declare it — a page off the list is never a bug; offline its link is greyed and the generic « indisponible hors ligne » dialog explains it.
- Every page on the list is downloaded for every viewer its role reaches, at each launch of the installed app: a page costly to render is paid by everyone.
- Declaring a page doesn't change its `role_min`, its route, or how it is served online.

## Search engines (`Core\Seo\SeoRegistry`)

A module offers its public pages to search engines in `/sitemap.xml` (ARCHITECTURE.md §8.137) by declaring them under `module.json`'s `seo` key — the shape of `offline`: the module declares, `Core\Module\ModuleManager` registers its entries into `Core\Seo\SeoRegistry` while loading it, and a disabled module offers nothing.

```json
"seo": [
  { "path": "/calendar" },
  { "provider": "Modules\\News\\Seo\\NewsSeoPages", "prefix": "/news" }
]
```

- A **fixed page** is a `path` of plain segments (`/calendar`): lowercase letters, digits, `-` and `_`, no trailing slash, never `/` (the home page is the core's).
- A **provider** is a class implementing `Core\Seo\SeoPageProvider` — `seoPages(): list<Core\Seo\SeoPage>` (a path, the date the page last changed only when it is reliable, and a description when the page does not render one itself) and `seoPage(string $path): ?SeoPage`, the same answer for the one page being shown, without building the list (it gives the page its canonical address and its `<meta name="description">`; test that every listed page answers itself identically) — with the `prefix` its pages live under. A class that does not exist or is not a provider is refused when the manifest loads. A page it names outside its prefix, or with a query string, is dropped. Register the instance from the module's block of `public/index.php`: `$seoPageProviders->register(new \Modules\News\Seo\NewsSeoPages($newsArticleRepo));` — `tests/Architecture/SeoPageProvidersAreWiredTest` fails while a declared provider is not registered.
- **Offer only what an anonymous visitor reads and what the page itself lets an engine index**, decided by the content's own rule: `NewsSeoPages` asks `Article::isEffectivelyIndexed()`, `RentalSeoPages` offers only what `findAllPublic()` returns. Never a route with a token, a feed, a tracking, payment, form or action page.
- The list is computed on every request to `/sitemap.xml`, the same for every caller: keep the provider to one or two queries.

## Help topics (`Core\Help\HelpRegistry`)

A module documents its own pages by shipping Markdown topics in a `help/`
directory at the module root — same aggregation shape as `cookies`/
`notifications`/`offline`: `Core\Module\ModuleManager` registers the
directory into the single shared `Core\Help\HelpRegistry` while loading
the module, and a disabled module's topics simply never exist. **No
manifest section is needed**: dropping a `.md` file into `help/` is the
whole integration. The optional `module.json` section only renames the
directory:

```json
"help": { "dir": "help" }
```

One file per topic, named `{id}.md`, front matter between `---` lines
(`key: value` per line, lists comma-separated — deliberately not YAML):

```
---
id: reserver-un-local
title: Demander la location d'un local
summary: Choisir des dates libres et envoyer une demande.
category: Premiers pas
role_min: public
question: Comment réserver le local d'une unité scoute ?
question: Que se passe-t-il après l'envoi de ma demande ?
paths: /locations/*
related: suivre-ma-demande
---

Corps en Markdown…
```

- `id` must match the file name and be unique across core + every module
  — a collision is a load error, and `tests/Core/Help/HelpInvariantsTest`
  pins the whole corpus.
- `role_min`: below it the topic exists nowhere (panel, index, search,
  direct URL — 404). Same role vocabulary as routes. Declare the floor of
  the page the topic documents, not the audience you had in mind: a topic
  above its page's floor leaves the people who can open that page without
  help. `tests/Core/Help/HelpMenuCoverageTest` fails on that for a menu
  page; below one, it is on you.
- `category`: one of the five the corpus uses — `Premiers pas`,
  `Espace membres`, `Espace animateurs`, `Espace chefs d'U`,
  `Configuration` (`Core\Help\HelpService::CATEGORY_ORDER`, which is also
  the order `/aide` shows them in). An unknown category still renders,
  alphabetically after those five; introducing one is a product decision,
  not a shortcut around picking the right existing one.
- `paths`: pages the topic covers, in three forms — exact
  (`/locations`), direct child (`/locations/*`, the path plus exactly one
  segment; `offline`'s exact/child semantics), and a segment pattern
  where a `*` stands for one whole segment anywhere
  (`/mes-locations/*/reglages`, `/locations/suivi/*/*`). Use the third
  for a page hanging off an id, which the first two cannot name at all.
  A pattern matches segment count for segment count, so a rule for a page
  never also claims the pages under it. Every declared path must
  correspond to a real registered GET route, or the invariant test fails.
  Empty is valid: the topic is then only reachable from `/aide`.
- Body sections start at `##` (the title already is the page's `<h1>`).
  Write to the editorial charter in design.md §7.11 — vouvoiement, the
  §7.1 lexicon, ~400 words, at most one `> ` warning callout, no external
  link but the federation's.
- What the renderer understands, and nothing else: `##` headings,
  paragraphs, bullet lists, numbered lists, an indented continuation line
  that joins the item above it, `**gras**`, `*italique*`, `` `code` ``,
  one `> ` callout, and an image under `/assets/`. No tables, no code
  fences, no nested lists — and **no relative links**: only an absolute
  `http(s)://` URL becomes an `<a>`, so `[voir](/aide/x)` renders as its
  own source text. Point at another topic with `related`, and name a page
  by its label rather than its route.
- `question`: **two to four per topic, mandatory**, one per line — the
  only repeatable key, because a real question contains the comma
  `paths`/`related` split on. Write them as somebody would TYPE them into
  the search box, not as a table of contents: « Comment envoyer un mail
  personnalisé depuis un fichier Excel ? », not « Publipostage ». They are
  the field that carries the vocabulary real people use when it differs
  from your title, which is most of the time, and one source feeds both
  the instant search and the help assistant's catalogue. Each must end
  with `?`, stay under 80 characters, and be unique across the whole
  corpus — two topics claiming one question is a real ambiguity, not a
  duplicate to tolerate. **If you cannot write a second genuine one, the
  topic is describing a screen instead of documenting a task**: rewrite it
  rather than pad the list. `tests/Core/Help/HelpInvariantsTest` enforces
  all of it.
- `discovery` (optional): where the topic sits in the « Le saviez-vous ? »
  running order (ARCHITECTURE.md §8.95) — **a whole number, lowest offered
  first, or `off`**. In practice the corpus writes four values: `1` for a
  capability somebody can plainly not know about and that saves them time
  — it will be one of their first cards; `3` for a special case, or a
  variant of a topic already tagged `1`; `off` for what is never
  discovered — account hygiene, a legal obligation, a technical operation,
  each consulted at the moment it is needed. The default is `2` and **is
  never written**: an absent key already means it, and the test refuses
  the value spelled out. `0` is taken, by `installer-application`, and
  stays a set of one — everything below `1` leads the whole promoted set,
  and two topics there means the seed picks which one leads. Any other
  integer is legal (15 slots between 3 and the rest) and is for a real
  ordering decision, never for grading finely what 1, 2 and 3 already say.
  A value that is neither `off` nor a whole number is a load error,
  exactly like an unknown `role_min` and for the same reason — a silent
  downgrade turns a typo into a topic that never appears. The charter that
  decides which value a topic carries is design.md §7.11;
  `tests/Core/Help/HelpDiscoveryInvariantsTest` holds the floor (three
  promoted topics per role floor), the ceiling, and the single leader.
- `audience` (optional, #1813): `<module>.<name>` keeps the topic's
  **tips** to part of its role — `audience: rental.asset_manager` offers
  the Locations management topics only to the accounts that manage an
  asset, although any `identified` account may read them. It narrows the
  tips and nothing else (ARCHITECTURE.md §8.95). The answer is a module's:
  declare the short names in `module.json` —
  `"help": { "audiences": ["asset_manager"] }` — implement
  `Core\Help\Discovery\HelpAudienceProvider` (a bounded query: it runs on
  the tips' hot path), and register it in your block of
  `public/index.php` with
  `$helpAudienceRegistry->register('<module>', new …)`. An audience no
  enabled module declares — module off, typo — is a load error that keeps
  the topic readable and offers it to nobody, never to everyone; with
  `discovery: off` it is refused, since nothing would ever evaluate it.
- **Every topic that is not `discovery: off` is also a card**, and the
  card is read away from its page (#1802): it is the FIRST `question:`,
  then `title:`, then `summary:`, shown to someone visiting an unrelated
  page who has not seen yours. So write those three to stand alone: the
  feature's name as the interface writes it, ideally in that first
  question (« Téléphone d'urgence : que se passe-t-il si… ? »); a summary
  that answers or states the capability in one or two short sentences,
  never one that only announces what the article explains; no field
  repeating another. A breakdown diagnostic, an exceptional operation or a
  detail nobody looks for outside that feature's help is `discovery: off`.
  design.md §7.11 « Une carte se lit hors de sa page » has the full
  charter; `HelpDiscoveryInvariantsTest` refuses the part a test can see.
- **Quote a control exactly as the screen writes it.** A topic that says
  « à catégoriser » where the page shows « À catégoriser » is already
  drifting, and `tests/Core/Help/HelpLabelDriftTest` fails on a citation
  that appears nowhere in the interface. Its short ALLOWLIST is for the
  six things a citation legitimately is when it is not a label — reported
  speech, an example value, a browser's own menu, a template with a
  placeholder, a shorthand naming two controls at once, a feature named
  in prose — and nothing else.
- A new end-user-facing page should ship with a topic covering it, in the
  same change (AGENTS.md § Module creation checklist).

## Recording an entity's change history (`Core\Audit`)

When your module owns something a chief will ask questions about later — "who changed this price, and when?" — record the changes and render the timeline instead of inventing a per-module events table. `Core\Audit` is that table generalised (ARCHITECTURE.md §8.66).

```php
$this->auditService->record(
    'my_module_thing', $thingId, 'price',
    '2 450 €', '2 650 €',                      // ALREADY formatted for a reader
    AuditSource::Human,
    'Prix révisé par le propriétaire',          // optional sentence
    null,                                       // optional opaque source reference
    $actorUserAccountId                         // null = automatic
);
$page = $this->auditService->page('my_module_thing', $thingId, 1, AuditService::DEFAULT_PER_PAGE);
```

```twig
{% include 'partials/audit_timeline.html.twig' with {
    entity_type: 'my_module_thing', entity_id: thing.id,
    audit_page: audit_page, labels: { price: 'Prix' }, collapsed: true
} only %}
```

- **Not the journal.** `JournalService` is the installation's administrative log and forbids personal data; this is a timeline on one entity's page and may hold the values. Use both for a sensitive action: one line for the administrator, one for the entity.
- **Pass values already formatted.** The component never formats, parses or compares them — that is what lets one table serve prices, dates and free text. It also means it cannot tell a real change from a no-op: do not call `record()` when nothing changed.
- **Every value is encrypted, always**, including ones that look harmless. The consequence to plan around: **the history is not searchable or filterable**.
- **Register an access checker in `public/index.php`**, inside the block that knows your module is enabled: `$auditAccessResolver->register('my_module_thing', fn(int $id): bool => ...)`. An unregistered entity type is **denied** — forgetting this does not open the timeline, it closes it, which is the intended failure direction. The route's `role_min: chief` is a floor, not your answer.
- `field_key` is a machine name (`price`, `status`), never the label: the `labels` map owns the wording, so rewording a field never rewrites its history.
- **When a person asks to be erased**, call `anonymiseValues($entityType, $entityIds, $fieldKeys)` rather than deleting rows. That a field changed, when and by whom is not the personal data — the values were.

## Protecting a public form (`Core\Security\HumanCheck`)

Any route with `role_min: "public"` that accepts a POST from a visitor who might not be identified — a response form, a contact form, anything anonymous submission-shaped — should go through `Core\Security\HumanCheck\HumanCheckService` (`ARCHITECTURE.md` §8.31) rather than rolling a module-specific anti-spam mechanism. No captcha, no external service, nothing to configure per module beyond the four core `SettingService` keys that already apply site-wide.

A module depends on core here directly (dependency module → core), no interface, no composition-root wiring — `HumanCheckService` is a plain core service like `EncryptionService` or `JournalService`, constructed once in `public/index.php` and passed to whichever controllers need it.

**1. On the GET that renders the form**, generate a challenge for a non-identified session and pass it to the template:

```php
'human_check' => $accountId === null
    ? $this->humanCheck->generateChallenge('my_module_form_key')
    : null,
```

**2. In the Twig template**, inside the `<form>`, one line:

```twig
{% include 'partials/human_check_fields.html.twig' with { human_check: human_check } %}
```

That's the entire integration surface — the partial renders the signed token and the honeypot field (hidden via a CSS class, never inline style — SECURITY.md §9's CSP), styled and made keyboard/screen-reader-unreachable already. Nothing else to add to the template, no extra JS.

**3. On the POST that handles the submission**, verify before doing anything else with the data:

```php
$result = $this->humanCheck->verify(
    'my_module_form_key',           // same key used to generate the challenge
    AuthSession::isAuthenticated(), // or your own "is this session identified" check
    $request->getBodyAll(),         // full body — the honeypot's field name isn't known in advance
    $request->getServer('REMOTE_ADDR', '')
);

if (!$result->accepted) {
    // Re-render the SAME form with a fresh challenge and a generic error
    // message — never a dead-end error page, and never a message that
    // reveals which of the three barriers triggered.
    return $this->render('@my_module/my_form.html.twig', [
        // ...whatever the visitor already entered, so they don't retype it...
        'submit_error' => 'Une erreur est survenue. Veuillez réessayer.',
        'human_check' => $this->humanCheck->generateChallenge('my_module_form_key'),
    ]);
}
```

`verify()` never touches `$_SESSION`/`$_POST` itself — the Controller is the one reading the request and deciding whether the session is identified, then passing both in as plain parameters. An identified session always short-circuits to accepted, skipping all three barriers, so `generateChallenge()`/`verify()` calls for one are a harmless no-op if your form happens to also render for identified visitors.

The one thing a module never needs to declare: `human_check_rate_limits` is a core table (`schema/core.sql`), not something a module's own `schema.sql` touches, and its purge task is a core scheduled task already registered in both entry points — nothing to add to `module.json`'s `scheduled_tasks`.

If your form has its own, differently-scoped rate limiting already (e.g. a per-email counter for a login-adjacent flow), read `ARCHITECTURE.md` §8.31's magic-link example before deciding whether to also enable `HumanCheckService`'s own IP-based counter (`verify()`'s `$enforceRateLimit` parameter, default `true`) — two mechanisms counting the same abuse pattern in two different tables produce inconsistent thresholds and unexplained lockouts.

## Module lifecycle

1. **Discovery**: The `ModuleManager` scans `modules/` and reads `module.json` files.
2. **Activation**: Admin toggles the module on via Configuration générale. This runs `schema.sql`, registers default settings, and marks the module as enabled.
3. **Loading**: On every request, enabled modules have their routes, settings, cookies, menu pages, and task handlers registered.
4. **Deactivation**: Admin toggles the module off. Routes become 404, menu entries disappear. **Data and settings are never deleted.**

## Important rules

- **Editing a module's `schema.sql` needs no `version` bump** — the whole declared schema is migrated in one pass at deploy time (see the Database section above). Bump `version` when the module changes in a way its users should see, or when the manifest stops declaring a setting it used to.
- Never duplicate core functionality (auth, session, encryption, journal, mail, scheduler, cookie consent).
- Never modify `schema/core.sql` for module-specific needs.
- Never write your own log table — use `JournalService`.
- Never access `$_SESSION` or `$_POST` directly in services.
- All SQL must use prepared statements (no concatenation).
- Every route must have `role_min`.
- All code and comments in English; all UI text in French.
- Automated tests are mandatory for every feature. If your module ships its own `public/assets/js/` behavior that is deterministic and reasonably decoupled from the DOM (not just wiring existing core components like the chip picker together), add a Vitest spec under `tests/js/` exercising it — see `AGENTS.md` § Tests and `ARCHITECTURE.md` § 15. Your module's own PHP-side JavaScript never needs a Node/build dependency to ship — the test tooling stays dev-only.

## Reading a mailbox (`Modules\InboundMail\Api`)

A module that needs the replies people send about its own objects — a booking, an invoice, a registration — should not build IMAP, MIME parsing and attachment handling of its own. The `inbound_mail` module has all of it, and consuming it is the registry pattern above with one extra rule.

1. **Implement `Api\MessageConsumerInterface`.** Seven methods, and most of them are one line:

   - `consumerId()` — a stable string, your module id.
   - `analyze(CandidateMessage): AnalysisResult` — what you make of a message **as it arrives**. Return `MessageLink`s for what you are sure of and `MessageCandidate`s for what you are not; `AnalysisResult::nothing()` for "not mine", which is the ordinary answer. **Every consumer is asked and every answer is applied** — there is no first-claim-wins any more, so recognising a message no longer takes it away from anybody.
   - `analyzeStored(InboundMessage): AnalysisResult` — an optional **second pass**, run by a scheduled task after the message and its attachments are on disk. Everything expensive belongs here: extracting a PDF's text, reading an amount. `CandidateMessage` deliberately carries attachment **metadata only**, because reading bytes during a synchronisation would blow through `max_execution_time` on shared hosting — and a synchronisation that dies leaves the cursor unmoved, so the same doomed run repeats on every tick.
   - `onLinked(InboundMessage, MessageLink)` / `onUnlinked(InboundMessage, MessageLink)` — after an association is created, and after one is removed. `onLinked()` is where you turn attachments into documents of your own; **`onUnlinked()` is where you take them back**, and skipping it is a real bug: a message moved from one object to another used to leave its documents on the first, invisible to whoever manages the second.
   - `canRead(string $businessReference, array $linkedMemberIds, string $role): bool` — whether this requester may download an attachment of a message associated with that object of yours. `inbound_mail` does not know your authorisation rules and must not learn them, so it asks; answer with the same rule your own screens use. **Throwing is a refusal, never a grant.**
   - `describeEvidence(): array`, `triageAudienceLabel()`, `triageAudienceCount()` — French declarations shown on the mailbox configuration screen: what you propose on, and who would see the mail you sort. See point 5.

2. **Optionally, declare what you want kept** by also implementing `Api\MessageRetentionPreference` — two methods, both about the messages *you* claim:

   - `wantsRawHeaders(): bool` — keep the message's raw header block, encrypted and truncated. `Authentication-Results`, `Received-SPF`, `DKIM-Signature` and the chain of `Received` lines are where a mail diagnosis lives, and nothing else stored keeps them. They also carry **IP addresses and server names**, which is why nobody gets them by default.
   - `wantsBody(): bool` — return `false` if what people wrote is none of your business. A probe watching whether the site's own mail comes back needs the envelope and the verdict, not the correspondence. The body columns are then written empty rather than made nullable.

   **A consumer that does not implement this interface behaves exactly as it always has** — body kept, headers not — so there is nothing to add to an existing consumer. Where several consumers claim the same message the **wider** answer wins, each undeclared consumer answering the default: one module's frugality must not delete what another needs off the same mail.

3. **Ambiguity is silence, never a guess.** Several of your objects matching equally is a proposition at best and nothing at worst — never a link. Attaching a message to whichever of two candidates sorted first is worse than not attaching it, because the person reading the wrong file has no way to know it is the wrong file.

4. **Try the reliable identifications first, and say which one answered.** An explicit reference in the subject, then the thread headers (`InboundMailInterface::findReferenceByThread()` resolves those for you — you cannot look inside the other module's storage, and should not), then anything weaker, bounded. `Api\LinkOrigin` carries the answer, and your interface should show a weak match as the guess it is.

5. **Links versus propositions is a question of who decides.** A `MessageLink` is a certainty you are willing to act on unattended. A `MessageCandidate` is a guess you hand to somebody — so it carries a French label, a French explanation and an `evidenceType`, because « correspondance faible (sender_window) » tells a chief nothing they can decide on. A proposition somebody sets aside is set aside **for good**: `dismissed_at` is final, and re-emitting the same guess never resurrects it.

5bis. **Publish a directory if the Chef d'Unité should be able to file mail under your objects by hand.** `Api\ReferenceDirectory` is optional: `searchReferences(string $query, int $limit)` answers with `ReferenceSuggestion`s as a person names things (« Ferme du Bois-Joli — 12–22 juillet 2027 »), and must return an exact reference typed in full as a suggestion of its own, because `/courrier` only ever files towards a reference your search returned; `referenceUrl()` says where the object lives, and every rattachement on the message page links there. Without it your associations are still shown and your propositions still confirmed — the chief just cannot pick one of your objects freely.

5ter. **Say what became of an attachment if your module turns attachments into objects.** `Api\ReportsAttachmentFates` is optional: `attachmentFates()` returns one `Api\AttachmentFate` per attachment a link covers (`created`, `already_present`, `deleted`, `removed`, `refused`, `unreadable`, `pending`) and the message page shows it under the link. Without it a message linked to your module that produced nothing — you already held the file, somebody deleted it on purpose — looks exactly like a failure. Answer for the viewer you are given: leave `$url` and `$targetLabel` null when they may not see the object, and say the state alone. In the journal, one line per outcome with ids and a reason, never a sender, a subject or a file name (see `Modules\Finance\Mail\MailReceiptTrace`).

6. **There is no central rule about how strong a proposition must be**, and that is deliberate. The discipline belongs to you; the price of it is `describeEvidence()`, which publishes the signals you propose on so a superadmin reads what your module will do with a shared mailbox before opening it to you. `triageAudienceCount()` must count real people **for the scout year in effect** — the warning that shows it is the only guard-rail on that choice, so an estimate or a frozen figure makes it a lie.

7. **Analysis happens once, on arrival, plus that one deferred pass.** Nothing re-analyses a stored message on its own, ever: propositions appearing and disappearing as modules are updated, with nobody able to say why, is worse than none. A superadmin who enables your module on a box that has been collecting for months asks for a re-analysis explicitly.

8. **Register the consumer in the shared builder** in `public/scheduler-bootstrap.php` — one closure feeds both inbound-mail tasks, and two copies of that wiring would be two places for it to drift. If your `canRead()` needs request-scoped state (a session's email, the current scout year), register a **factory** into the web path's read registry in `public/index.php` instead of an eager instance: a page view must not assemble the cross-module graph to answer a question it is not asking.

9. **Consume `Api\InboundMailInterface` as a nullable dependency** for everything else — listing a thread, associating, detaching, moving, purging. Every method is scoped to your consumer id and one business reference, and there is deliberately no way to ask for anything broader.

9bis. **To say where your mail comes from, use `listMailboxSummariesFor($yourConsumerId)`**, never `listMailboxSummaries()`. It names the boxes whose effective scope lets you analyse — one dedicated to you, a shared one opened to you — with their state, and no others: a module page listing every box on the site reads as « all of these are mine » (issue #748). A disabled box in your scope stays, flagged by `is_enabled`; without a scope service nothing is in scope.

10. **`probeAddressesFor()` is the one method that hands you an address**, and the exception is narrow enough to be worth stating: `listMailboxSummaries()` gives a manager a name and a state precisely so the account address stays out of a picker, while this answers a *destination* — a diagnostic probe that cannot be addressed is not a probe. It answers for one consumer, about the enabled boxes that consumer may already analyse and no others, and a username that is not an e-mail address is left out rather than guessed at. Whatever you publish it through must be authenticated: an open route repeating this answer is a route handing out the installation's mailbox addresses.

Two things this module guarantees so you do not have to: **nothing is ever written to the remote mailbox**, and **an attachment is owned by its message**, so `/files/{id}` asks you before serving it rather than trusting a flat `role_min` floor.

What your own module still owns: whether the *user* in front of you may reach the reference you are asking about. `inbound_mail` cannot know your authorisation rules, so it does not try.
