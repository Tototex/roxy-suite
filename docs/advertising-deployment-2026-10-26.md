# Advertising first release — 2026-10-26

Deployed Roxy Suite 1.0.62 to the existing production installation and enabled the new Advertising module explicitly. Existing modules retain their previous defaults. Existing local Social Publisher edits were preserved and were not deployed by this task.

## Imported data

- 21 advertiser/prospect records, with duplicate prospect names merged into their existing advertiser records.
- 10 campaign records, marked Needs review with source notes preserved.
- 9 historical agreement PDFs deliberately matched to advertiser records. Private stored copies were verified against the original PDFs using SHA-256.
- No historical invoices, payments, customer accounts or report enrollment were inferred.
- The existing Grosses recipient list remains selected (three existing recipients). Reviewed campaign recipients can be enabled after the current advertisers and terms are confirmed.

The public advertising page now displays an inquiry form and customer portal link through the module's configurable page integration. Its existing Elementor content and rates were retained. The public page ID is configurable in Advertising Settings.

## Verification

- PHP syntax checks passed for all deployed source files and maintenance/test scripts.
- Governance regression passed, including explicit activation of new modules and preserving legacy module defaults.
- 15 advertiser email outbox regression checks passed with mail intercepted.
- Initial WordPress/WooCommerce integration testing exposed that the legacy WooCommerce datastore ignores a raw `meta_query`. Scoped metadata queries now translate correctly for legacy storage while retaining HPOS support.
- Final deployed-code WordPress integration test: **41 checks passed**, one invoice email intercepted, no external delivery. Covers source-key idempotency, contact/campaign validation, report recipient eligibility, ownership isolation, offered/accepted agreement immutability, changed price rejection, staff approval, printable agreement and portal rendering, no-tax invoice totals, duplicate billing periods, scoped order lookup and all seven admin tabs.
- Browser checks confirmed public inquiry creation and successful staff advertiser save. Both disposable browser test records and their activity records were removed. Imported data remains 21 advertisers, 10 campaigns and 9 agreements; advertising invoices remain zero.
- Anonymous public page returned HTTP 200 and includes the inquiry form and portal link.
- Advertising's structural health checks all passed.
- SHA-256 comparison confirmed **all nine deployed source files exactly match local files**.

## Operational notes

Customer invoices and outreach require staff action. Outreach starts disabled. Monthly audience reports continue through the existing Grosses sender. Historical data needs review before billing or switching report recipient ownership. Customer portal access requires deliberately linking an existing website account by email.

Contract template and new-contract late-fee policy are not automatically selected; the user's policy question remains open. Existing signed PDFs remain unchanged. No automatic renewal charge, late fee or billing schedule was enabled.

Code and pre-change module settings were backed up to the host's private deployment backup directory before deployment. Imported source JSON and source PDFs also remain outside the public website directory. Original Google Drive files were unchanged; no advertiser source data was added to Git.

## Follow-up release: 1.0.63

Added ongoing arrangements without required dates/contracts, structured paid-through/current-as-of confirmations, and editable internal/service report copies. Paid-period checks prevent rebilling confirmed paid periods without creating synthetic payments or revenue. The owner-approved records and recipient routing were applied from a private maintenance script; no source contacts, payment confirmations, or agreement contents were added to Git.

The candidate passed 51 WordPress/WooCommerce checks before deployment. All 51 passed again with the full Suite loaded after deployment; the fixture invoice email was intercepted and fixtures were cleaned up. Browser checks verified the managed reporting setting and an active ongoing trade with empty start/end dates. Setup itself attempted zero emails and left zero advertising invoices. Code and affected settings/records were backed up privately before changes.
