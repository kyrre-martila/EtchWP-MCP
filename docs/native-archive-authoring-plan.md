# Native archive and integration authoring

## Required changes

- Support native WordPress inherited Query and Query Pagination blocks, including previous, numbers and next, with correct serialization, parent constraints and editor round-trip verification. Verify actual Etch frontend compatibility before choosing the implementation; do not assume an Etch loop provides core Query block context.
- Expose permalink structure through native WordPress settings with manage_options, dry-run, revision checks, global acknowledgement, recovery and native rewrite handling. Verify custom structures and CPT routes.
- Expose posts_per_page with native validation and the same mutation safeguards.

## Investigate before expanding scope

- Dynamic current-date filters, current-post context in query arguments, relationship IDs, registered array/repeater metadata, taxonomy filters and archive pagination. Reuse existing functionality where possible; add only demonstrated missing capabilities.
- Registered shortcode and third-party block insertion for contact forms (e.g. Contact Form 7). Registration alone is not authorization: inspect renderer behavior, enforce explicit safe policy and native capabilities, reject unsafe attributes and arbitrary execution. No plugin-specific integration unless required.
- Prefer native schemas and validators where they provide equivalent security. Preserve explicit trust boundaries; no arbitrary PHP, SQL, scripts or unrestricted callbacks.

## Acceptance

- Regression tests for existing authoring and negative security tests for new capabilities.
- Licensed Etch integration tests, frontend page 1/2 with distinct results, correct links, single-post permalinks, no regression to front page or CPT routes, and editor round-trip.
- Verify contact form rendering with an approved integration without sending real mail in tests.
- Keep private licensed fixtures private. Do not release until checks and manual QA pass.
