# Advertising email identity — November 6, 2026

Added configurable advertising sender name, From address, Reply-To address and custom-From activation switch. Applied only to advertising outreach, advertising-linked WooCommerce emails and monthly advertiser reports. Site-wide mail configuration and credentials were preserved. Live files were compared with local files before deployment and backed up outside the public website.

Verification: changed PHP files passed syntax checks; 16 email-identity checks, 51 WordPress/WooCommerce workflow checks and 15 Grosses advertiser outbox checks passed. Test suites did not deliver any messages. The workflow suite's one invoice message was intercepted and its fixtures were cleaned up.

One separately authorized test was sent to the owner's specified address, with no CC or BCC. WordPress/SMTP accepted it; the received message arrived in Spam. Received headers showed that Gmail rewrote the requested custom From address to its default alias on a different domain. Reply-To was preserved. Authentication showed SPF and DKIM passing for the forwarding domain, but DMARC failing for the rewritten From domain. Gmail's visible spam explanation referred to similarity to previously identified spam; the exact weighting of authentication versus reputation is not known.

The configured Gmail account does not list the requested custom sender among its verified Send mail as identities. SPF currently authorizes Mailgun; received headers confirm Mailgun is involved in forwarding the owner's incoming mail. That does not establish that website outbound sending is authenticated for the desired domain.

The requested advertising identity is saved, Reply-To is active, and the custom From switch is disabled pending provider authorization and a new received-header test. Outreach remains disabled. No advertiser outreach or renewal email was sent by this work. Monthly report recipients, schedule and durable duplicate guards were preserved. Existing automatic reports use the existing site sender until a custom sender is enabled.

Next: establish authenticated outbound sending for the website's domain, preferably using an existing suitable provider account, then test preservation of the desired From address, DMARC alignment and mailbox placement before enabling the custom sender. No domain records, Gmail aliases, credentials or provider subscriptions were changed.

## Existing order-email follow-up

At the owner's request, tested the unchanged WooCommerce completed-order email class through the existing Gmail SMTP connection. Used an in-memory zero-total order (ID 0); no order, payment, stock or sales record was created. Exactly one message per destination was permitted, with no CC/BCC; no advertiser was contacted.

- Owner's business address: delivered to Inbox via Mailgun forwarding; final SPF, DKIM and DMARC passed. The original Gmail-to-Mailgun hop nevertheless showed DMARC failure, so this was not accepted as proof of direct external delivery authentication.
- Owner's signed-in personal Gmail address, bypassing business-address forwarding: delivered to Inbox in two seconds, preserved From info@newportroxy.com, SPF passed for the Gmail envelope address, no aligned domain DKIM signature, DMARC failed. Inbox placement in this account does not demonstrate authentication or guarantee delivery elsewhere.

The unchanged WooCommerce template also emitted Reply-To info@thenewportroxy.com. This was observed, not changed by this test. Other site email settings remain unchanged.

Saved the owner's revised preferred advertising identity: From info@newportroxy.com, name Newport Roxy Theater, Reply-To jason@newportroxy.com. Custom From remains disabled pending an authenticated direct test; outreach remains disabled. Advertising replies use Jason while existing scheduled reports retain the site sender. No provider migration or domain/DNS changes were made. The original claim that passing authentication at the forwarded business address would establish external deliverability was explicitly ruled out by the direct test.

## Resolution

The subsequent shared signing deployment resolved direct authentication while retaining Gmail SMTP. Both an owner-only WooCommerce retest and an advertising-style retest arrived in Inbox and passed SPF, domain-aligned DKIM and DMARC. Advertising From info@newportroxy.com is now enabled, Reply-To remains Jason, and outreach remains disabled. See `outbound-email-authentication-2026-11-06.md` for deployment, verification and private-key recovery details.
