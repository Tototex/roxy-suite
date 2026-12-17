# Google Business Profile Publishing

## Access

- Cloud project: Roxy Publisher (`newport-roxy-publisher`), number `404791474644`.
- Application submitted October 27, 2026. Case `5-7862000041326`.
- Profile: The Roxy Theater, Newport, Washington. Primary owner account confirmed in Google UI.
- Google estimated 7-10 business days for review. Do not submit duplicate applications.
- Access approved October 29, 2026 with 300 queries per minute. All three required APIs are enabled.

## Live Connection: October 29, 2026

- Created the Roxy Publisher OAuth app and Website web client with the exact production callback URI. Client credentials were saved through the website connection form; secrets are not recorded here.
- Added the profile owner as an OAuth test user and completed authorization.
- Loaded and selected The Roxy Theater, 120 South Washington Avenue, Newport, WA. The website confirmed profile and local-post endpoint access.
- Google publishing remains paused. Existing drafts were not approved, rescheduled, or published; no public Google test post has been sent.
- OAuth consent was moved to In production on October 29, 2026 after setting the homepage and publisher privacy-policy URL. Reconnected the owner after the mode change and reverified the selected location and local-posts endpoint. This is production mode, not a claim of Google brand verification.
- Updated the existing public publisher privacy page (31842, `/roxy-social-privacy/`) with the Google-specific data, permission, use, retention, and disconnection details. Source addendum: `docs/roxy-social-google-privacy-addendum.html`.
- Acceptance test: created one explicitly labeled temporary Update through the live publisher Google client and payload validator, without enabling or running the scheduled queue. Google returned PROCESSING, then LIVE. A separate signed-out browser displayed the Roxy image, complete test caption, and Learn more link.
- Removed that exact recorded Google post through the publisher removal method. The public result no longer contained it, and a complete Google local-posts list confirmed its absence. Google returned HTTP 500 rather than 404 when fetching the deleted resource directly, so removal verification relied on the successful DELETE, complete post list, and signed-out public view.
- Test audit row 16 remains marked removed; the test was not copied to Meta. All existing Google rows and Meta records compared equal to their pre-test snapshots. Scheduled Google publishing stayed disabled throughout.
- Private backup, one-off helpers, receipt, and verification summaries: `/home1/anrvxfmy/deploy-backups/roxy-google-production-20261029/`. No credentials are included in those test summaries.
- No scheduled draft was approved, rescheduled, or sent during the acceptance test.

## Scheduled Publishing Enabled: October 29, 2026

- At the user's request, enabled Google publishing after a fresh successful read of the selected profile's local-posts endpoint.
- Reviewed and approved Google rows 9, 10, and 11 (Meta sources 204, 205, and 206) for October 30, October 31, and November 1 at 10:00 AM America/Los_Angeles. Their schedules and captions match the approved Meta sources.
- Validated the payloads, published showing dates and runtimes, event ranges, links, and JPEG flyers. Public flyer, showing-page, and tickets-page checks returned HTTP 200. Browser review confirmed the flyers render and all three rows show Approved with Publishing enabled.
- The publishing cron event is scheduled. No immediate send was invoked; all three approved posts are future-dated. Past-due drafts 7 and 8 and removed test row 16 were left untouched.
- All Meta records remained byte-for-byte unchanged. Four November Stardust Meta sources (228-231) remain needs_review/pending with missing media; their Google copies are not yet prepared or approved. Resolve that content preparation before publishing those campaigns across platforms.
- Private review baseline and approval summaries are beside the production test evidence: `enable-before.json`, `enable-review-summary.json`, and `enable-approve-summary.json`.

## Connection After Approval

1. Enable Google My Business API (v4 local posts), My Business Account Management API, and My Business Business Information API in the approved project.
2. Configure Google OAuth consent and a Web application OAuth client. The required scope is `https://www.googleapis.com/auth/business.manage`.
3. Register the exact redirect URI displayed under Social Posts > Google > Google Connection. Production: `https://newportroxy.com/wp-admin/admin-post.php?action=roxy_social_google_callback`.
4. Save the client ID and secret, connect with the profile owner, load profiles, then select and verify the Roxy profile. This verifies both profile discovery and read access to the local-posts endpoint.
5. Enable Google publishing explicitly. Create a separately approved future Google draft and test public visibility. API approval does not replace OAuth authorization. OAuth apps left in Testing can have short-lived refresh grants; confirm the appropriate production consent configuration before unattended scheduling.

## Behavior

- New manual drafts automatically get a Google draft. Showing campaigns get theirs once AI captions are ready (or use the normal template when AI is disabled), using the first image or the showing's featured poster for video drafts. The Google tab retains Prepare Google Draft for manual recovery. The original Meta row is not modified.
- Copies are unique per source draft. Review the Google copy independently; later Meta edits do not silently change an approved Google copy.
- Initial support: a single JPG/PNG flyer, up to 1,500 text characters, an HTTPS ticket/schedule link, and Update or Event. No video or carousel publishing in this version.
- Event dates use WordPress local time, matching the Business Profile timezone. Review the copied event range and title; unknown film duration proposes 120 minutes and must be reviewed. Event titles are limited to 58 characters.
- Saving clears approval. Approval requires a verified, enabled connection and a future publish time. Automatic preparation and the bounded five-minute upcoming-draft reconciliation create drafts only; they never approve or enable Google publishing. Reconciliation also prepares existing upcoming drafts that have finished captions.
- The existing five-minute publishing hook runs a separate Google queue. Google failures and approvals never change Facebook/Instagram status or schedules.
- Explicit atomic claims, revision checks, and stored remote resource names prevent duplicate workers and stale edits. An interrupted create, timeout, 5xx, redirect, or malformed receipt requires remote review. There is no blind create retry. An operator may return a receipt-less ambiguous draft to Draft only after explicitly confirming that no post exists remotely.
- Google PROCESSING is not Posted. The worker polls existing resources using GET until LIVE or REJECTED. Check Google Status also refreshes an existing receipt without creating another post.
- Remove Google Post deletes only the recorded Google resource; identity remains for audit. An ambiguous removal requires checking Google, not blindly recreating content.
- Pausing or disconnecting stops new Google sends without deleting remote posts. Changing credentials/profile pauses publishing and old approved drafts cannot silently retarget another profile.
- Credentials and cached access tokens use the existing authenticated encryption helper. OAuth state is random, expiring, single-use, and bound to the logged-in administrator's session. Connection actions require manage_options; draft actions use the existing Roxy admin permission and CSRF checks.

## Verification

- `tests/social-google-regression.php`: isolated HTTP/database fixtures, no external posts.
- `tests/social-google-wordpress.php`: real WordPress schema/revision/paused-queue checks; creates and removes only its own unapproved fixture. Run only while Google is paused.
- Real OAuth, profile discovery, publishing, moderation, visibility, and removal remain acceptance tests after Google grants access. A successful mocked create is not evidence of public visibility.

## Official References

- https://developers.google.com/my-business/content/prereqs
- https://developers.google.com/my-business/content/basic-setup
- https://developers.google.com/my-business/reference/rest/v4/accounts.locations.localPosts
- https://developers.google.com/my-business/reference/rest/v4/accounts.locations.localPosts/create
- https://developers.google.com/my-business/reference/accountmanagement/rest/v1/accounts/list
- https://developers.google.com/my-business/reference/businessinformation/rest/v1/accounts.locations/list
- https://developers.google.com/identity/protocols/oauth2/web-server

## Deployment: October 27, 2026

- Deployed three Google classes and the two integration changes; local/live SHA-256 hashes match for all five PHP files. Existing live Admin/module files matched their local pre-change versions before deployment.
- 70 isolated Google regression checks, 11 real WordPress database checks, and 106 existing Meta publisher regression checks passed. PHP syntax checks and git diff whitespace checks passed.
- Browser verified connection controls, publishing paused, profile setup instructions, a video-to-flyer draft copy, editable event dates/link/text, successful save, disabled approval, and cancellation/reopening controls. The draft flyer rendered successfully.
- Temporary database/browser fixtures were removed. Google queue empty, no credentials configured, Google publishing paused. No Google post was sent.
- All 47 existing Meta rows were byte-for-byte unchanged: before/after JSON SHA-256 `34ab7342faa9fdd65022f7c6200611823e452cc5339fb8e4c4811a1c8fe95cf5`.
- Private server backup and verification evidence: `/home1/anrvxfmy/deploy-backups/roxy-google-20261027/`.
- Google approval, real OAuth connection, a public Google test post, and its removal remain outstanding acceptance steps.

## Automatic Draft Preparation: October 27, 2026

- Store inserts and successful draft snapshot saves emit `roxy_social_draft_saved` after releasing their locks. Google handles preparation failures independently so a Google insert failure cannot fail a successful Meta save or corrupt its returned ID.
- New manual sources prepare immediately. Generated sources prepare when their captions are ready; if AI is disabled, the normal campaign template can be used. Existing Google copies, including edited, cancelled, approved, or published copies, are never overwritten or reopened automatically.
- The five-minute hook reconciles up to 25 missing upcoming Google copies, before the normal publishing worker. Source uniqueness protects repeated or concurrent preparation. This performs database preparation only and does not require API approval, credentials, or publishing to be enabled.
- Backfilled five Google drafts for sources 203, 220, 204, 205, and 206. Four November sources still await finished AI captions and will be picked up automatically once ready. A second backfill created zero copies.
- Verification: 79 isolated Google checks, 20 live automatic-workflow checks, 63 Store snapshot checks, and 106 Meta publisher checks passed (268 total). The legacy snapshot test's obsolete blocking-caption assertion was updated to match the existing advisory schedule-check behavior; no caption validation runtime behavior was changed.
- The live workflow fixture verified manual creation, AI completion, idempotence, preservation of independent Google edits/cancellation, recovery after a simulated Google insert failure, and zero outbound HTTP requests. All private fixtures were removed.
- Browser verified five draft rows, five loaded flyers, paused publishing, and disabled approval controls. All 47 Meta rows remained byte-for-byte unchanged; Google contains five unapproved drafts and publishing remains disabled.
- Live/local file hashes match for Store, GoogleQueue, and GoogleAdmin. Private rollback/evidence directory: `/home1/anrvxfmy/deploy-backups/roxy-google-auto-20261027/`.
