# Site forms (EXT:siteforms)

Multi-site support for the database storage of the TYPO3 form framework (EXT:form),
accessible client-side validation for its frontend forms, and a per-site archive of form
submissions with retention cleanup.

In an installation with several sites, each site's forms are stored with that site, get a
site-specific identifier, and appear only in that site's form plugin. In the frontend, every form
checks its fields in the browser before it is sent, with the same rules and messages as the server.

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
- **Client-side validation** in the frontend, with the server's error messages, an error summary
  and WCAG 2.2 AA in mind. See "Client-side validation".
- A finisher **"Store submission (site)"** that stores each submission as JSON on the site root page,
  a backend module **"Form submissions"** to browse them per site, and deletion after 30, 60 or
  90 days, by button or by the scheduler (`siteforms:cleanup`). See "Storing submissions".
- A **guard against endless finisher loops**: a confirmation that shows the form itself no longer
  sends mails over and over. See "Confirmation loop guard".
- Form mails are **sent from the installation's sender address**, so the mail server doesn't
  reject them. The sender an editor entered becomes the Reply-To address. See "Sender address".
- Labels in English and German.

There is no site set. The only table of its own is `tx_siteforms_submission`. The only
configuration is the client-side validation switch (see "Switching it off") and the sender
address settings (see "Sender address").

## Installation

```bash
composer require taketool/siteforms
vendor/bin/typo3 extension:setup -e siteforms
vendor/bin/typo3 cache:flush
```

`extension:setup` also creates the table `tx_siteforms_submission`.

Then move forms that already exist on pid 0 to their sites (see "Moving existing forms").
Until you do, they keep working in the frontend, but they are no longer offered in any form
picker.

**After every update** run `extension:setup -e siteforms` and `cache:flush` again. New versions
add services, constructor arguments or table columns. Until the caches are flushed, TYPO3 keeps
using the old compiled dependency injection container. The backend module then fails with an HTTP 500
(`TypeError … __construct(): Argument #n … must be of type …`), even though the code is fine.
Updating through the Extension Manager flushes the caches automatically.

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

## Client-side validation

### Why

EXT:form validates only on the server. Users learn about a missing or wrong value after a full
round trip. Core already renders some HTML5 attributes (`required`, `minlength`, `min`, …), but
browser validation is not a solution:

- Many themes, Bootstrap Package among them, render forms with `novalidate`, so the browser checks
  nothing.
- The browser's error bubbles disappear after a few seconds, are not reliably announced by screen
  readers, use the browser's language instead of the page's, and have different texts than the
  server.
- Most of EXT:form's validators (string length with a message, regular expressions, counts, file
  size, date ranges) have no HTML5 counterpart.

### What it does

- Each field gets its validation rules as JSON (`data-siteforms-rules`) on its wrapper. The
  messages are **translated on the server** with EXT:form's own `TranslationService`, so they are
  identical to the messages after a server round trip: per-element `validationErrorMessages`,
  form translation files and the page language all apply.
- **When it checks:** a field the user changed is checked when focus leaves it. Moving between
  the options of one radio or checkbox group doesn't count as leaving it. Once a field shows an
  error, it is checked on every change, so the error disappears as soon as the value is valid.
  On submit, every field of the current form page is checked.
- **Error summary:** if a submit finds errors, nothing is sent. An error summary at the top of the
  form page lists every error as a link to its field, and receives focus. The same summary is
  built from server-side errors after a round trip. Errors with no client-side rule (for example
  custom validators) therefore look the same.
- **Inline errors:** the message appears below the field. The control gets `aria-invalid="true"`,
  and the message's id is added to `aria-describedby` (the field description stays). For radio and
  checkbox groups, the group carries `aria-describedby` and every option carries `aria-invalid`.
  The form's `errorClassAttribute` (Bootstrap: `is-invalid`) is set on the wrapper and the controls.
- **No double announcements:** inline errors have no `role="alert"`. The focused summary is what
  screen readers announce.
- **Required fields:** the `*` mark is `aria-hidden`. Screen readers announce the `required`
  attribute instead. A note "Fields marked with * are required." is shown on pages with required
  fields.
- **Buttons:** the "previous" button (`formnovalidate`) is never blocked. After a valid submit, the
  submit button is disabled to prevent double submits, and enabled again when the user comes back
  with the browser's back button.
- **Server stays authoritative.** Every value is validated again on the server. The client rules
  are deliberately lenient where browser and PHP differ (e-mail syntax, regular expressions), so the
  client never rejects a value the server would accept.
- **Without JavaScript** everything works as before: server validation, and native browser
  validation where the theme doesn't set `novalidate`.

### Validator mapping

| EXT:form validator | Client rule |
|---|---|
| NotEmpty | required (a file uploaded on an earlier form page counts as filled) |
| EmailAddress | `something@something` (lenient; the server does the real check) |
| StringLength | minimum/maximum characters, line breaks counted as two like the server receives them |
| Number, Integer, Float | the same syntax checks as the Extbase validators |
| NumberRange | number, then range |
| Alphanumeric | letters and digits (Unicode) |
| Text | no `<` followed by a non-space character, as `strip_tags()` |
| RegularExpression | the PCRE pattern as JavaScript `RegExp`. Patterns with modifiers other than `i`, `m`, `s`, `u`, or that JavaScript can't compile, are left to the server. |
| Count (MultiCheckbox, MultiSelect) | number of selected options |
| FileSize (FileUpload, ImageUpload) | file size via the File API |
| `allowedMimeTypes` of FileUpload / ImageUpload | the browser's MIME type of the chosen file. Files the browser reports no type for are left to the server. |
| DateRange (Date element) | minimum/maximum date; relative dates such as `today` or `-18 years` are resolved when the form renders |
| any other validator | not checked in the browser, only on the server |

As on the server, every rule except "required" accepts an empty value.

### How it's built

- `Configuration/Form/ClientValidation/config.yaml` is a form configuration set (auto-discovered by
  EXT:form, priority 200). It adds `renderingOptions.siteformsClientValidation: true` and the
  partial root path `100: EXT:siteforms/Resources/Private/Frontend/Partials/`.
- Partials, copies of core's with small changes:
  - `Field/Field.fluid.html`: the data attributes on the wrapper, and an always-present (hidden)
    error container `<uniqueIdentifier>-errors`, so `aria-describedby` can point to it.
  - `Field/Required.fluid.html`: `aria-hidden` on the `*`.
  - `Page.fluid.html`: the error summary, the required-field note, and the CSS and JavaScript
    assets.
- The form template (`Form.fluid.html`) is **not** overridden. Theme wrappers such as Bootstrap
  Package's stay intact. The JavaScript finds each form through its error summary and sets
  `novalidate` itself.
- `Classes/ViewHelpers/ClientRulesViewHelper.php` (`siteforms:clientRules`) maps validators to
  rules and translates their messages.
- `Resources/Public/JavaScript/form-validation.js`: a dependency-free ES module, no build step.
- `Resources/Public/Css/form-validation.css`: minimal styles. Error text has a contrast above
  4.5:1 and a warning sign, so colour isn't the only signal. The summary has a visible focus
  outline. Themes can override everything.

If a site package overrides `Field/Field`, `Field/Required` or `Page` itself, it needs a partial
root path key above 100 and should take over the changes listed above.

### Switching it off

- For one form, set this in its definition:

  ```yaml
  renderingOptions:
    siteformsClientValidation: false
  ```

- For the whole installation, disable the form configuration set (in `config/system/additional.php`):

  ```php
  $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['form']['disabledSets'][] = 'taketool/siteforms-client-validation';
  ```

## Storing submissions

### Why

EXT:form sends submissions by e-mail. Core's `SaveToDatabase` finisher can write to a table, but it
needs a table per form and a field mapping, it is configured in YAML only, and nothing in core
shows or deletes those records. Mails get lost, and editors can't see later what was sent.
Personal data also must not be kept forever.

### The finisher

The form configuration set `Configuration/Form/SubmissionStorage/` (`taketool/siteforms-submission-storage`,
priority 200) adds the finisher **"Store submission (site)"** (`SiteformsSubmission`) to the form
editor. It has no options. Add it to a form like any other finisher, usually before
"Confirmation" or "Redirect".

`Classes/Domain/Finishers/SubmissionStorageFinisher.php` writes one row per submission to
`tx_siteforms_submission`:

| Column | Content |
|---|---|
| `pid` | Root page of the site the form was submitted on (the frontend request's site), like the site's form definitions |
| `crdate` | Submission time |
| `site_identifier` | Site identifier |
| `form_identifier` | Form identifier. The form plugin renders forms as `<identifier>-<content element uid>`; the suffix is removed, so submissions of one form are grouped together on every page. |
| `form_persistence_identifier` | uid of the database form, or the `EXT:…` path of a YAML form |
| `form_label` | Form label in the page language |
| `page_uid` | Page the form was submitted on |
| `language_id` | Site language id |
| `data` | JSON snapshot of the submitted values (see below) |

Outside a site the finisher fails with EXT:form's finisher error message, and the error is logged.

### The JSON snapshot

```json
{
  "version": 1,
  "fields": [
    {"identifier": "topic", "label": "Topic", "type": "SingleSelect", "value": "b", "display": "Option B"},
    {"identifier": "attachment", "label": "Attachment", "type": "FileUpload", "value": null, "display": "cv.pdf",
     "files": [{"uid": 12, "name": "cv.pdf", "size": 1234, "mime": "application/pdf"}]}
  ]
}
```

- Every enabled field of every enabled form page, in form order, with **label and type at the time
  of submission**. The detail view needs nothing from the form definition, so it keeps working when
  the form is changed or deleted.
- `value` is the raw value (strings, arrays for multi-value fields, dates as ISO 8601).
  `display` is what EXT:form shows in mails: option labels instead of keys, formatted dates,
  file names. Core's `FormValueResolver` computes it.
- **Not stored:** Honeypot, Password, AdvancedPassword, StaticText and ContentElement, and
  containers (Page, Fieldset, GridRow, GridColumn), which have no value of their own.
- **Uploads** (FileUpload, ImageUpload) are stored as FAL file uid, name, size and MIME type. The
  file stays where EXT:form put it (`…/form_<hash>/`). Deleting a submission deletes its files, see
  below.

### Table and permissions

`Configuration/TCA/tx_siteforms_submission.php`:
- `readOnly` and `hideTable`: records are written by the finisher and handled in the module only.
  They don't show up in the list module.
- No `delete` field: deletions are final.
- `security.ignorePageTypeRestriction`: like the form definitions, the records live on the root page.

Editors need the table in their backend group: "Tables (listing)" to see submissions, "Tables
(modify)" to delete them. They also need the site root page in their web mount. Admins can always
do both.

## Submissions module

"Form submissions" (`siteforms_submissions`) sits in the "Content" group, after "Forms". The icon is
the core's forms icon with a second sheet behind it, offset to the bottom right like a shadow cast by light
from the top left. The second sheet shows that the module holds many submitted forms. The sheet uses the
core icons' secondary style (`currentColor` at 40 % opacity), so the icon follows the backend's light and
dark themes. The module has the page tree. The selected page's site decides
which submissions are shown. Pages outside any site show a hint.

- **Overview:** one panel per form, **the form with the most recent submission first**. Each panel
  shows the number of submissions, the date of the latest one, and its 20 most recent submissions,
  newest first, with date, the first three filled values and the language. "Show all" opens a paged
  list (50 per page) of that form.
- **Collapse and expand:** a button in each panel's header collapses or expands its submissions,
  like the tables of the "Records" module. The state is stored per user and per form in the
  backend user settings (`moduleData.siteforms_submissions.collapsedForms`, the same mechanism the
  "Records" module uses for `collapsedTables`), so a collapsed form stays collapsed on the next
  visit. Form identifiers carry the site prefix, so the state is per site as well.
- **Rows:** the first column holds the selection checkbox. Every other cell (date, values, language)
  links to the detail view.
- **Selection:** each form panel (and the paged list) has its own selection, built on the core's
  multi-record selection (`@typo3/backend/multi-record-selection.js`), the same one the "List"
  and "Redirects" modules use: check all, check none, toggle, row click and shift-click ranges. Once
  something is checked, a "Selection" bar offers **Export selected (CSV)** and **Delete selected**.
  The core's own delete action isn't used, because it deletes through DataHandler and would leave the
  uploaded files behind. Delete selected asks for confirmation and removes the submissions with
  their files, exactly like the other delete actions.
- **CSV download:** each form panel has a "CSV download" button for all submissions of that form;
  "Export selected" downloads only the checked ones. Columns: date, language, page ID, then one column
  per form field. The field columns are the union of all exported submissions in order of first
  appearance, so values of fields that were later removed from the form aren't lost; the header is
  the field's label in the newest submission. Cells hold the display value (option labels instead of
  keys), uploads the file names. The file is UTF-8 with BOM and `;` as separator, so spreadsheet
  programs with a German locale open it directly. Values starting with `=`, `+`, `-`, `@`, tab or
  carriage return get a leading `'` so spreadsheets don't run them as formulas (CSV injection).
  Every export is logged (info) with user, site, form, count and whether it was a selection, as
  exports contain personal data.
- **Detail view:** date, form, site, page and language, then every stored field with label,
  identifier, type and display value. Line breaks are kept, HTML is escaped. Files are linked if
  they still exist, otherwise marked "file no longer available".
- **Delete one submission** (detail view), for example for a GDPR deletion request.
- **Delete old submissions** (overview, docheader): a dropdown button offers "older than 30, 60 or
  90 days". After a confirmation that names the site and the number of days, every submission of
  the current site older than that is deleted, with its files. It sits in the docheader because it
  acts on the whole site, not on one form panel. Users without modify access don't see it. The
  docheader only takes buttons and dropdowns, and its items are links or buttons, so the items
  carry their configuration as JSON and `submission-selection.js` posts the request with the
  backend's CSRF token after the confirmation.

Delete actions and the export of a selection are POST requests with the backend's CSRF token.
Viewing and exporting need read access (`tables_select`), deleting needs modify access
(`tables_modify`) on `tx_siteforms_submission`. A selection is checked on the server: if one of the
posted submissions doesn't belong to the current site and form, nothing is exported or deleted and
the attempt is logged as a warning. A submission of another site is neither shown nor deleted. A user without modify permission who tries to delete gets an error message,
and the attempt is logged as a warning.

## Dashboard widget

With EXT:dashboard installed, the widget "Latest form submissions" (`siteforms_latest_submissions`,
group "General") shows the 5 most recent submissions: date, form label and the first filled value.
Every row links to the submission's detail view in the submissions module.

Its setting "Site" lists the sites whose submissions the user may read, plus "All my sites" (the
default). The rule is the same as in the module: admins see everything, other users need read access
to `tx_siteforms_submission` and access to the site's root page. With "All my sites" and more than one
site, each row also shows the site. If the widget covers exactly one site, its footer links to that
site's overview in the module. A site the user later loses access to shows nothing, not everything.

EXT:dashboard is only suggested. The widget class is excluded from the autoloaded services and
registered in `Configuration/Services.php` only if the dashboard is installed, as the core's own
optional widgets do.

## Retention cleanup: `siteforms:cleanup`

```bash
vendor/bin/typo3 siteforms:cleanup --days=90                       # all sites
vendor/bin/typo3 siteforms:cleanup --days=30 --sites=site-a,site-b # some sites
vendor/bin/typo3 siteforms:cleanup --days=60 --dry-run             # only count
```

- `--days` is required and must be 30, 60 or 90, the same choices as in the module.
- `--sites` takes site identifiers, comma-separated. Without it, every site is cleaned. An unknown
  identifier is an error, so a typo in a scheduler task fails instead of silently doing nothing.
- The output lists deleted submissions and files per site.

**Scheduler:** the command is schedulable. In the Scheduler module, create a task "Execute console
commands", choose `siteforms:cleanup` and set `days` and `sites`. Different retention periods for
different sites need one task per group of sites. The extension doesn't require EXT:scheduler;
without it, run the command from cron.

### Deleting files

`Classes/Service/SubmissionCleanupService.php` is used by the module and by the command:

- "Older than N days" counts from today's midnight, so a daily task deletes whole days.
- For each deleted submission, the uploaded files listed in its JSON are deleted through FAL.
- A file still used by a `sys_file_reference` (for example, an editor put it on a page) is kept.
  This is logged as info.
- After a file is deleted, its folder is removed if it is empty and was created by EXT:form
  (`form_<hash>`), as core's `DeleteUploads` finisher does.
- A file that can't be deleted is logged as a warning and counted as failed. The submission is still
  deleted, because the personal data in the JSON must not stay just because a file is locked.

## Confirmation loop guard

### Why

The Confirmation finisher can show a content element instead of a text message. If an editor picks
the content element that contains the form itself, an endless loop follows in a single request.
Rendering the confirmation renders the form plugin. The plugin sees the same POST data and finishes
the form again, with every finisher: mails, stored submissions, and the Confirmation finisher, which
renders the form once more. It goes on until PHP stops the request. PHP's
`max_execution_time` counts CPU time only, not time spent waiting on mail or the database, so this
can mean thousands of mails. The same happens with a shortcut or container element that includes the form.
EXT:form has no protection against it.

The guard is always active. It has no configuration.

### How

Two parts:

1. **Direct case** – `Classes/Domain/Finishers/SafeConfirmationFinisher.php` replaces core's
   Confirmation finisher (form configuration set `Configuration/Form/ConfirmationGuard/`,
   `finishersDefinition.Confirmation.implementationClassName`). If the chosen content element is
   the content element that renders the form, it shows the confirmation message instead (core's
   default message if the message is empty) and logs a warning. Everything else is core's behaviour.
2. **Every other case** – `Classes/EventListener/RepeatedFinishGuard.php` listens to
   `AfterCurrentPageIsResolvedEvent`. When a form is about to run its finishers, it records the form
   (identifier including the content element uid) in TYPO3's runtime cache, which lives for one
   request. If the same form comes to its finishers a second time in that request, the listener
   sends it to its first page instead: no finisher runs again, the form is displayed, and a warning is
   logged. Visitors then see the form below the first part of the confirmation. The logged warning
   tells admins which form to fix.

A simple recursion counter in the finisher doesn't work. The form plugin is uncached
(`USER_INT`): when the confirmation renders it, TYPO3 only inserts a placeholder and runs the plugin
later in the request, after the finisher has returned.

The form editor shows a hint below the Confirmation finisher's content element field.

If another extension also replaces `finishersDefinition.Confirmation.implementationClassName`,
the form configuration set with the higher priority wins (this one: 200). The event listener works
either way.

## Sender address

### Why

Many mail servers and SMTP accounts only accept mail from their own address. Anything else is
rejected, for example with `550 Sender address is not allowed`. Mail from a foreign domain also
fails SPF and DMARC checks at the receiving end and lands in spam.

Form editors don't know this. In the email finishers they enter their own address as sender, or
`{email}`, the visitor's address, so that replies go to the visitor. The mail server rejects the
mail, the finisher throws an exception, and visitors only see "Due to a technical problem your form
could not be submitted". The later finishers, including the confirmation, don't run.

### What it does

`Classes/EventListener/EnforcedSenderAddress.php` listens to `BeforeEmailFinisherInitializedEvent`,
so it covers both EmailToSender and EmailToReceiver. Before each mail is built:

- A sender that is `$GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress']` or is in the
  allow list (see below) stays unchanged.
- Any other sender is replaced by `defaultMailFromAddress`. Placeholders such as `{email}` are
  always replaced, because the visitor picks their value.
- The original sender, with the sender name, becomes the Reply-To address. If the finisher already
  has Reply-To recipients, they stay and the original sender is dropped.
- The sender name stays. If it's empty, `defaultMailFromName` is used.
- An empty sender is filled with `defaultMailFromAddress`, where core would throw an exception.
- Each replacement is logged as a warning with the form identifier, so admins can correct the form.

Without a valid `defaultMailFromAddress`, nothing changes: the extension doesn't know which address
the mail server accepts.

### Configuration

Admin Tools > Settings > Extension Configuration > siteforms:

- `enforceSender` (default: on) switches the feature off for the whole installation.
- `allowedSenderAddresses`: further senders the mail server accepts, comma-separated. An entry
  starting with `@` allows a whole domain, for example `@example.org`.

For one form, set this in its definition:

```yaml
renderingOptions:
  siteformsEnforceSender: false
```

## Limitations

- Only the **database** storage is site-aware. YAML forms in extensions or file mounts are shared
  by all sites, as in core.
- If two sites share the same root page, the first one found owns that storage location.
- Client-side validation covers the validators listed in "Validator mapping". Custom validators
  are checked on the server only.
- Stored submissions follow the site, not the page: an editor with the site root in their web
  mount sees all submissions of that site.
- Retention is limited to 30, 60 or 90 days.
- The sender check only sees the finisher options. Senders set by other extensions after
  `BeforeEmailFinisherInitializedEvent`, or by custom finishers that don't dispatch it, are not
  checked.
- The extension builds on core classes marked `@internal` (`DatabaseStorageAdapter`,
  `FormDefinitionRepository`, `DatabasePermissionChecker`, `TranslationService`,
  `FormValueResolver`). Check them after
  TYPO3 updates.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE). This is the license TYPO3 itself uses and the one
required for extensions published in the TYPO3 Extension Repository (TER).
