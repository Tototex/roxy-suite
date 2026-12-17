# Publisher health, attribution and calendar

## Scope

- Social Posts now includes Calendar and Publishing Health tabs.
- Calendar lists Meta and Google on their independent local schedules, with media/Story flags, missing-media and repetition warnings, and showing coverage. Manual campaigns can be explicitly associated with published showings through coverage selectors. These associations are planning-only and never edit approved drafts.
- Publishing Health flags failed/review states, overdue approved posts (15-minute grace), and incomplete platform/Story receipts. Google retains its existing LIVE/processing/rejected state handling and remote checks. Existing Google status controls and live links are available here.
- Hourly health checks rotate through five recent Meta posts and three Google receipts. Meta verification uses GET only, saves checked time and returned permalinks separately, and never retries publishing or deletes content. Provider confirmation is not a guarantee of audience reach or unauthenticated visibility.
- Outbound first-party links receive platform-specific UTM parameters and a source post ID. Approved caption snapshots are unchanged. Existing external URLs are left alone. Google tracks its CTA; Instagram captions exceeding the platform limit after tracking retain their original text.
- WooCommerce's existing order-attribution mechanism supplies checkout source data, including consent behavior. No extra tracking cookies are introduced. Classic and block checkout hooks copy recognized campaign/post attribution onto orders. Order admin links back to the source post.
- Health includes source-attributed ticket admissions and net ticket revenue (excluding tax) within the latest 100 paid/refunded orders. Refunds reduce results; this is explicitly a bounded sample, not a full historical revenue report. Product-to-showing metadata identifies admission items.

## Limits

- Existing public posts are not rewritten with tracking parameters. Attribution starts with newly published tracked links and depends on WooCommerce/browser consent and session continuity. It cannot reliably attribute Instagram bio visits to a specific caption, cross-device purchases, or untracked links.
- Manual posts need explicit showing associations for coverage counts. Coverage associations do not imply any new approval or publication.
- Health badges are in-app warnings, not email/SMS notifications. Old ambiguous posts are never automatically republished.
- Email providers, mailing lists and email schedules are unchanged.

## Verification and recovery

- 18 isolated tracking/health assertions; 79 existing Google regression assertions; 106 existing Meta publisher assertions.
- Eight live WordPress read-only/unsaved-order checks, including enabled Woo attribution and unchanged publishing data.
- Exact pre/post-deployment snapshot matched for source and Google post records, approval/schedule data and enablement settings.
- Live browser review covered Drafts navigation, Calendar and Publishing Health. The manual check button confirmed both Meta destinations for five recent posts and obtained Instagram permalinks.
- No public test posts, paid checkouts, real orders or emails were created during testing. Full consent/browser-to-paid-checkout attribution has not been exercised with a real purchase.
- Scoped deployment used one long-lived SSH connection. Candidates and original files remain under `/home1/anrvxfmy/deploy-backups/roxy-social-insights-20261029/`. Only seven publisher files were deployed; unrelated local changes were not included.
