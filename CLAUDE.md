# Siteforms

`taketool/siteforms` (extension key `siteforms`, namespace `Taketool\Siteforms`) makes EXT:form's
database storage (TYPO3 v14.3+, table `form_definition`) multi-site:

- New forms are stored on the root page of the chosen site instead of pid 0.
- Form identifiers get the site identifier as prefix (`site-a-contactForm`).
- The form plugin's picker lists only the forms of the content element's site.
- `siteforms:assign <uid> <site>` moves existing forms.

It also adds accessible client-side validation to EXT:form frontend forms (form configuration set
`Configuration/Form/ClientValidation/`, partials in `Resources/Private/Frontend/Partials/`,
`ClientRulesViewHelper`, `Resources/Public/JavaScript/form-validation.js`). Messages must stay
identical to the server's, and the server stays authoritative.

It also stores submissions: finisher `SiteformsSubmission` (form configuration set
`Configuration/Form/SubmissionStorage/`) writes a JSON snapshot to `tx_siteforms_submission` on the
site root page. The backend module `siteforms_submissions` lists them per site. Submissions and
their uploaded files are deleted by the module (30/60/90 days) and by `siteforms:cleanup`. Both go
through `SubmissionCleanupService`. With EXT:dashboard installed, the widget `siteforms_latest_submissions`
(`Classes/Widgets/`, registered conditionally in `Configuration/Services.php`) shows the latest 5.

A loop guard (`SafeConfirmationFinisher` via `Configuration/Form/ConfirmationGuard/`, and the
`RepeatedFinishGuard` event listener) stops a confirmation that renders the form again from running
the finishers in an endless loop.

The `EnforcedSenderAddress` event listener replaces email finisher senders the mail server may
reject by `defaultMailFromAddress` and keeps the original sender as Reply-To (extension
configuration `enforceSender`, `allowedSenderAddresses`).

This is a public extension (TER). Keep code, labels and README free of installation- or
customer-specific details such as site names, page uids or domains.

`README.md` explains the reasons, design decisions and every feature. Read it before changing
anything, and keep explanations there rather than in code comments. Every label needs English
(`locallang.xlf`) and German (`de.locallang.xlf`).

Core classes used here (`DatabaseStorageAdapter`, `FormDefinitionRepository`,
`DatabasePermissionChecker`, `TranslationService`, `FormValueResolver`) are `@internal`. The partials are copies of
core's EXT:form partials. After a TYPO3 update, check them first.
