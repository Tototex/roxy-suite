# Advertising module

Roxy Suite Advertising adds private advertiser, campaign, agreement and activity records, WooCommerce invoices, a customer account section, private artwork/contract storage, and an inquiry form.

## Staff workflow

1. Review imported advertiser contacts and campaign dates, price, payment cadence and artwork. Imported data starts with reporting disabled and campaign status Needs review. Source notes remain visible. Payments are not inferred.
2. Set current campaigns to Scheduled or Active with actual start/end dates. Cash, trade and trial are separate billing types. Trade records hold agreed value, both sides' obligations and fulfillment.
3. Link an advertiser to an existing WordPress customer account to grant that account access to the advertiser's portal records. One account may represent multiple advertisers. No customer accounts or invitations are created by import.
4. Create an agreement draft and enter the terms, or set the reusable contract template in Settings. Offering preserves the exact terms and campaign snapshot. Customers type their name and expressly accept in My Account > My advertising. Staff approves activation after acceptance. Changed campaign terms require a new offer. Historical PDFs are preserved separately from digital acceptance.
5. Prepare renewal creates one draft per original campaign end date. Review the proposed dates, price and obligations, then create the new agreement.
6. Create an invoice explicitly with the amount, billing period and due date. Review the pending WooCommerce order, then Send invoice. Cash advertising fees have no added tax. Check/offline payments can be recorded using the existing WooCommerce order workflow. Imported data, agreements, daily checks and renewals do not create invoices or send customer messages.
7. Outreach sends only when staff submits a reviewed message and outreach is enabled in settings. Expiration and follow-up tasks appear on the dashboard. The first release does not automatically send renewal notices or charge saved payment methods.

## Saved outreach drafts

Advertising > Outreach lists private saved drafts. Review draft opens its advertiser, subject and message for editing. Save draft never calls mail and works while outbound outreach is disabled. Sending remains an explicit staff action requiring the existing outreach setting. Drafts use optimistic revision checks to reject stale saves; unchanged saves retain the same durable send request identifier. The exact saved draft is archived after successful sending, while concurrent edits are retained. A draft can also be opened with `tab=outreach&advertiser_id=ID`.

Public prospect research is retained in advertiser Notes, including priority, source URL, checked date, alternate contacts and fit suggestions. Alternate research contacts are not automatically placed in CC. Research imports do not activate campaigns, enroll prospects in monthly reports, create customer accounts or invoices, or send outreach.

`tests/advertising-drafts-wordpress.php` checks draft persistence, sanitization, unchanged-save idempotency, stale-edit rejection, invalid advertiser/type rejection, send-request identity, unchanged settings, and live admin rendering with delivery intercepted.

## Monthly audience reports

Grosses remains the only monthly report sender and retains the week-start-month attendance rule and its existing durable send guard. Advertising supplies optional period-aware recipients to that sender. It does not schedule a second report email.

Reporting source initially remains Existing Grosses recipient list. Once current clients are reviewed, set each eligible advertiser to Active, enable their monthly audience report, verify campaign dates, then switch to Reviewed Advertising campaigns. This selects opted-in active advertisers with at least one reviewed Scheduled/Active/Ended campaign overlapping the report period. A campaign ending during the month remains eligible for that month's report. Draft/review-required/cancelled campaigns are excluded. Zero eligible recipients is a clean skip. Grosses test sends still go only to its test recipient.

## Public page and customer portal

The endpoint is the site's WooCommerce My Account URL followed by `roxy-advertising/`. It displays only records linked to the signed-in account, eligible monthly audience reports, invoice payment links, offered/accepted agreements and shared private files. Customers can upload artwork or request changes/renewals. Staff sees requests and pending approvals on the dashboard.

`[roxy_advertising_inquiry]` creates prospects without sending email. Set Public advertising page ID to append the inquiry form and portal link to an existing page; its current page-builder content is retained.

PDF, MP4, JPEG and PNG uploads are stored outside the website's public directory. Downloads require a signed-in authorized account and a nonce. Advertiser contacts, original documents and extracted import JSON are never placed in Git.

## Import tools

`tools/maintenance/advertising-source-import.py` reads the source workbook and prints an import JSON payload. It preserves source notes, normalizes dates and enums, merges duplicate advertiser/prospect names and flags conflicting source data. Source keys prevent duplicate records; reimport does not overwrite later staff edits.

`wp eval-file tools/maintenance/advertising-import.php /private/source.json /private/documents [apply]` previews counts by default. `apply` imports the source data and an optional `documents` manifest (`relative_path`, `advertiser_source_key`). Documents are matched deliberately and tagged Historical; no payment, signature or current activation is inferred. Repeat imports repair missing document links and skip completed copies.

## Verification and limits

`tests/advertising-workflow-wordpress.php` exercises real WordPress/WooCommerce storage, contact/campaign validation, idempotent imports, temporal report recipients, agreement snapshots, ownership isolation, invoice creation and duplicate guards, and admin rendering. All mail is intercepted and generated fixture records are removed. Reporting settings are overridden only in the test request.

The module supports both legacy WooCommerce order storage and HPOS by translating its scoped metadata queries for the legacy datastore. Invoice email requests are guarded against repeated clicks; ambiguous email attempts need review in WooCommerce's email logs.

First-release limits: staff creates/sends invoices and outreach; no recurring auto-charge, automatic late fees, proof of playback or playlist automation. Billing tables show the latest 100 matching invoices. File uploads are additionally limited by hosting upload settings. Contract templates must be reviewed by the theater before customer use.

## Advertising email identity

Advertising Settings provides an editable sender name, From address, Reply-To address, and Use advertising From address switch. The identity applies only to Advertising outreach, WooCommerce emails tied to advertising orders, and Grosses monthly advertiser summaries. Other site mail retains its existing configuration. The SMTP connection and credentials are never changed by these settings.

Keep the From switch disabled until a received test confirms the provider preserves that address and authenticates the domain. A paused custom From retains the site sender while still applying the advertising Reply-To address. Provider-side rewriting can happen after WordPress accepts the message, so a successful mail call does not establish sender authenticity or inbox placement. Check the received headers. Outreach remains a separate explicit staff setting.

`tests/advertising-email-wordpress.php` checks message scoping, header validation, installed SMTP hooks, paused-sender fallback and unchanged transport without contacting SMTP. The workflow and Grosses outbox regression tests intercept all mail.

## Confirmed payments and ongoing arrangements (1.0.63)

Campaigns now record Paid through and Billing confirmed up to date as of separately from WooCommerce transactions. A confirmation does not create a payment, receipt, invoice or historical revenue. Invoice creation rejects a period covered by Paid through; monthly billing also rejects months through the last confirmed current month. The next unpaid month remains available for staff review.

An existing arrangement can be marked Ongoing and Active without invented start/end dates or a contract. The module records when the arrangement was confirmed, so absent historical dates do not silently imply coverage of earlier report months. Ongoing trades remain excluded from cash invoicing. Paused, ended and unreviewed ongoing campaigns do not qualify for future monthly reports.

Reviewed-campaign reporting supports a separate editable Always copy these monthly report recipients field for internal/reporting-service copies. Advertiser contacts are added only for opted-in active advertiser accounts with eligible campaigns. Copy and advertiser addresses are deduplicated. Changing recipients does not send or resend any report; the existing Grosses schedule and outbox remain responsible for sending.
