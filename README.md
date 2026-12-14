# Site forms (EXT:siteforms)

Multi-site support for the database storage of the TYPO3 form framework (EXT:form).

In an installation with several sites, each site's forms are stored with that site, get a
site-specific identifier, and appear only in that site's form plugin.

| | |
|---|---|
| Composer | `taketool/siteforms` |
| Extension key | `siteforms` |
| TYPO3 | 14.3 or later |
| Requires | `typo3/cms-form` (database storage, table `form_definition`) |
| License | GPL-2.0-or-later |

## Why this extension exists

Since TYPO3 v14.3, EXT:form can store form definitions in the database (table
`form_definition`) instead of YAML files. Core keeps all of them in one global pool:

- `DatabaseStorageAdapter::write()` always creates new forms with `pid = 0`.
- The form manager offers only one storage location, "Database", which means pid 0.
- The TCA of `form_definition` has `rootLevel = 1`, so records cannot be stored on a page.
- Form identifiers (for example `contactForm`) must be unique across the whole installation.
  If a second site creates "Contact form", it gets `contactForm_1`.
- The form plugin's picker lists every database form of every site.

In a multi-site installation, for example one site per customer, brand or municipality, editors of
one site see and select forms of all other sites.

Most of the pid plumbing is already in core:
- The form manager passes the chosen storage location as a pid (`StorageContext`).
- `DatabasePermissionChecker` checks each form record's pid against the editor's web mounts.

Only the points above stop it from working. This extension fills those gaps without patching
core.

## Features

- New database forms are stored on the **root page of the chosen site** instead of pid 0.
- The form manager offers **one storage location per site** the editor may write to, and shows
  which site each form belongs to.
- Form identifiers get the **site identifier as prefix** (`site-a-contactForm`). Each site
  can have its own "contactForm".
- The form plugin's picker lists **only the forms of the content element's site**, for admins
  too.
- The CLI command **`siteforms:assign`** moves existing forms, for example from pid 0, to a site.
- Labels in English and German.

There is no configuration, no site set and no database table of its own.

## Installation

```bash
composer require taketool/siteforms
vendor/bin/typo3 extension:setup -e siteforms
vendor/bin/typo3 cache:flush
```

Then move forms that already exist on pid 0 to their sites (see "Moving existing forms").
Until you do, they keep working in the frontend, but they are no longer offered in any form
picker.

## How it works

### Design decisions

- **Forms are stored on the site root page.** Each site's root page is usually in the web mount of
  that site's editors, so permissions work without extra setup. There is no extra storage folder
  and no setting.
- **Identifiers get the site identifier as prefix.** Core checks identifier uniqueness globally
  and before it knows the target site. The prefix makes identifiers unique per site while core's
  check keeps working unchanged.
- **The picker filters by the content element's site, for admins too.** Otherwise admins see every
  site's forms in every site.
- **Decorator, not a core patch.** Core's adapter class is `final readonly` and marked
  `@internal`. The extension wraps it through the DI container, and everything it doesn't change
  goes to the core class.

### Storage adapter

`Classes/Storage/SiteAwareDatabaseStorageAdapter.php` decorates
`TYPO3\CMS\Form\Storage\DatabaseStorageAdapter` (`Configuration/Services.yaml`, `decorates:`).
The decoration moves the `form.storage.adapter` tag to the decorator, so the form framework sees
exactly one `database` adapter: this one.

| Method | Behaviour |
|---|---|
| `write()` for a new form (`NEW…`) | The pid from the form manager must be a site root page the editor may write to. The identifier gets the site prefix and, if taken, a `_1`, `_2`, … suffix. The record is created with core's `FormDefinitionRepository::add()`, so core's DataHandler guard and logging still apply. |
| `write()` for an existing form | Core, unchanged. The form keeps its pid and identifier. |
| `getFormManagerOptions()` | One storage location per site the editor may write to, labelled "Database – <site title> (<site identifier>)". pid 0 is no longer offered. |
| `isAllowedStorageLocation()` / `isAccessible()` | Based on the same list. An editor without write access to any site root page doesn't see the database storage at all. |
| `findAll()` | Core's list, with each form's storage location set to its site. Forms still on pid 0 are labelled "Database – all sites". |
| everything else (`read`, `delete`, `exists`, …) | Core, unchanged. Core's permission checks already work per pid. |

Who sees which form in the form manager comes from core's `DatabasePermissionChecker`: the editor
needs table access to `form_definition` and the form's page in their web mount. Admins see all
forms, with their site shown.

### TCA

`Configuration/TCA/Overrides/form_definition.php` sets:

- `ctrl.rootLevel = -1`: records are allowed on pages and on pid 0 (existing forms stay valid).
- `ctrl.security.ignorePageTypeRestriction = true`: DataHandler would otherwise refuse
  `form_definition` records on standard pages.

### Identifiers

`Classes/Service/FormIdentifierService.php` builds `<siteIdentifier>-<identifier>`:

- An identifier that already has this site's prefix keeps it.
- An identifier with another site's prefix gets that prefix replaced, for example when moving with
  `siteforms:assign`.
- On a collision it appends `_1` … `_99`, then a timestamp, like core's `getUniqueIdentifier()`.

Core first generates the unprefixed identifier (`contactForm`) and checks it globally. The
adapter then adds the prefix when writing. The identifier is part of the rendered form's HTML
(form and field ids), so prefixed identifiers are visible in the frontend markup.

### Form picker per site

The "Form" content element (`CType = form_formframework`) has a form selection
(`settings.persistenceIdentifier` in the FlexForm). Core fills it with every form the backend user
can read, from every storage.

`Classes/EventListener/FormPickerSiteFilter.php` adds two listeners that run after core's
`DataStructureIdentifierListener`:

1. `siteforms/add-page-to-identifier` (`AfterFlexFormDataStructureIdentifierInitializedEvent`)
   adds the content element's page uid to the FlexForm data structure identifier
   (`siteforms-pageId`). For a new element inserted after another one, the negative pid is
   resolved to that element's page.
2. `siteforms/filter-form-picker` (`AfterFlexFormDataStructureParsedEvent`) resolves the page's
   site and removes every database form that is not stored on that site's root page. Forms
   still on pid 0 are removed as well.

What stays in the list:

- the empty entry,
- forms from YAML files (`EXT:…` and file mounts); this extension does not touch them,
- the database forms of the current site,
- the currently selected form even if it belongs to another site, labelled "(other site)".
  Saving the content element doesn't silently drop its form.

Pages outside any site leave the list unchanged. The frontend is not filtered: a content element
renders the form whose uid it references.

## Moving existing forms: `siteforms:assign`

```bash
vendor/bin/typo3 siteforms:assign <uid> <siteIdentifier>
# example
vendor/bin/typo3 siteforms:assign 12 site-a
```

The command moves the `form_definition` record to the root page of the site and sets the
prefixed identifier (`contactForm` becomes `site-a-contactForm`). It writes directly to the
database (no DataHandler, no backend user needed) and flushes the page caches, because rendered
pages contain the old identifier. Content elements reference forms by uid, so they keep working.

## Limitations

- Only the **database** storage is site-aware. YAML forms in extensions or file mounts are shared
  by all sites, as in core.
- If two sites share the same root page, the first one found owns that storage location.
- The extension builds on core classes marked `@internal` (`DatabaseStorageAdapter`,
  `FormDefinitionRepository`, `DatabasePermissionChecker`). Check them after TYPO3 updates.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE). This is the license TYPO3 itself uses and the one
required for extensions published in the TYPO3 Extension Repository (TER).
