# Shared outbound email authentication — November 6, 2026

## Ticket resends (verified December 16, 2026)

- Prefer WooCommerce or WordPress wp_mail with the Roxy Suite signer enabled. This path signs info@newportroxy.com with the theater's DKIM key. A direct test with a sample QR attachment passed SPF, DKIM and DMARC in the owner's Gmail inbox.
- For a manual Gmail resend, explicitly use From: newportroxy@gmail.com and Reply-To: info@newportroxy.com. This combination also passed all three checks. Do not select the info@ alias as From in Gmail: it bypasses the WordPress signer and a Yahoo recipient rejected that route with 550 5.7.9.
- If SMTP authentication fails, stop the batch. Reconcile Sent messages and failure notices against billing addresses and active tickets before retrying. Retry only confirmed failures or unsent messages, never the entire batch.
- Test changes by sending a non-admission sample directly to a controlled inbox, not through a forwarding address. Check the recipient's Authentication-Results, including the DKIM signing domain and DMARC alignment. A Sent label alone does not prove delivery.

The existing Gmail SMTP connection sends WooCommerce order messages, Grosses reports, inventory mail and advertising mail. A direct owner-only WooCommerce test previously reached Inbox but failed DMARC: its Gmail envelope domain did not align with the displayed From domain and there was no aligned DKIM signature. Forwarding through the owner's business address obscured this because Squarespace's Mailgun forwarding added a separate aligned signature. Squarespace DNS confirmed the forwarding preset.

## Change

Kept the existing authenticated Gmail SMTP connection, credentials, From info@newportroxy.com, forwarding MX records, SPF record and DMARC policy. Added an independent 2048-bit RSA DKIM signature on the website before SMTP delivery. Published only the public verification key at `roxy202611._domainkey.newportroxy.com`, TXT, TTL 1800, through Squarespace DNS. Existing forwarding and website records were retained.

`RoxySuite\MailAuth` is loaded centrally, so same-domain messages use signing regardless of the originating Suite module or WooCommerce email type. It does not send messages or change transport. Signing uses `roxy_suite_mail_auth` with enabled, domain and selector fields. The private key is generated and retained only outside the public website, under `roxy-private/mail-auth/` beside the WordPress installation, in a directory with mode 0700 and a file with mode 0600. No private key, mail credentials or customer data is stored in Git.

Signing is restricted to the configured From domain and does not replace another configured signer. The code clears its own state when the shared mailer is reused for another domain or signing is disabled. An unavailable/insecure key leaves existing transport running and emits a rate-limited server warning, rather than interrupting order mail.

## Verification

- PHP syntax checks passed before deployment.
- 18 signing checks passed against the candidate and again against deployed code: installed SMTP hooks retained, plain text and HTML with attachment MIME generation signed, no private key in messages, reused mailer isolation, disabled signing, existing signer preservation and selector path rejection. No delivery from this suite.
- 16 advertising email identity checks, 51 WordPress/WooCommerce workflow checks and 15 Grosses advertiser outbox checks passed with delivery intercepted. One fixture invoice email was intercepted; test records were cleaned up. **100 checks total on deployed code.**
- Real WooCommerce completed-order retest, direct to the owner's personal Gmail (no forwarding): arrived in Inbox, SPF PASS, DKIM PASS for newportroxy.com with selector roxy202611, DMARC PASS. In-memory zero-total order, persisted ID 0; no order, charge, stock adjustment or revenue entry was created.
- Real advertising-style plain-text test, direct to the same owner: arrived in Inbox, SPF PASS, DKIM PASS for newportroxy.com and DMARC PASS. Received From info@newportroxy.com and Reply-To jason@newportroxy.com were explicitly verified. No CC or BCC.
- SPF still authenticates the Gmail envelope address; aligned DKIM provides DMARC alignment for the displayed theater domain. No claim is made that the unchanged SPF record now authorizes Gmail to use a custom-domain envelope.

Advertising's requested info@ From identity is enabled after the successful direct test, with replies routed to Jason. Outbound outreach remains disabled. No advertiser, studio or vendor was sent a test or resend; existing report schedules and duplicate guards were retained.

## Backup and recovery

Protected rollback settings, previous Suite loader and staged code are outside the public website under `deploy-backups/outbound-auth-20261106/`. The private signing key remains in `roxy-private/mail-auth/`; it must be included in protected hosting backups when migrating/restoring the site and must never be committed or put into public uploads. The public DNS record alone cannot recreate the private key.

Disable signing with the enabled flag in `roxy_suite_mail_auth` to retain the previous sending behavior, or restore the previous Suite loader if reverting the code. Advertising identity and outreach settings are separate from domain signing. Authentication passing does not guarantee inbox placement for every recipient; these results describe actual direct tests in the owner's Gmail.
