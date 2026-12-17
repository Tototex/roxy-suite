# Unified Social Publisher Deployment

Deployed October 29, 2026 to the Newport Roxy production site.

## Admin workflow

- The Social Posts page now has a unified Drafts view and a Settings view. Hangar Assets remains its own media workflow.
- Drafts shows one source row with Facebook, Instagram, and Google destinations, shared caption/schedule controls, and per-platform approval state. Google-specific copy, media, event range, and link remain available under the row's Google preview/options.
- Settings groups publishing defaults and the Facebook/Instagram, Google, Hangar, AI, and video configuration sections. Legacy admin links continue to open their corresponding settings or editor.
- Google-only drafts remain drafts in the source queue; they cannot accidentally enter Meta approval or publishing paths.

## Data and publishing safeguards

- Existing Meta and Google queues, provider IDs, workers, and schedules remain separate. The unified screen coordinates them without merging provider records.
- Explicit shared edits synchronize Google content only when requested; a customized Google version is preserved otherwise. Deselecting Google cancels only its unposted queued copy.
- Combined saves and approvals use revision checks and a database transaction. Stale edits, invalid selections, and readiness failures roll back rather than partially changing platform states.
- Published or ambiguous provider receipts prevent unsafe content edits or automatic retries. Removing a source cancels an unposted Google copy while retaining its audit history; posted Google history is not silently deleted.
- The “Post to Meta now” action explicitly targets Meta; Google retains its own schedule.
- Opening or switching admin views does not modify publishing records.

## Verification

- 31 unified workflow assertions, including the final production-records-unchanged assertion.
- 17 read-only rendering assertions across Drafts, filters, Google previews, Settings sections, and legacy links.
- 23 bulk-editor regression assertions.
- 106 Meta publisher regression assertions.
- 79 Google queue/client regression assertions.
- 63 snapshot regression assertions.
- PHP syntax checks and JavaScript syntax check passed.
- Live browser QA covered shared caption/time save, combined approve and unapprove, and selecting Instagram while cancelling only the test Google copy.
- The isolated test draft used a far-future schedule and was removed. Final live comparison confirmed all original Meta and Google records, Google enablement, and the publishing cron were unchanged. No public test post was created.

## Deployment recovery

Pre-deployment copies and test artifacts are retained in the private server directory:

`/home1/anrvxfmy/deploy-backups/roxy-social-unified-20261029/`
