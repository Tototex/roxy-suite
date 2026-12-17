# Shared publisher defaults

Deployed October 30, 2026, using one persistent SSH connection.

## Workflow

- Drafts now uses Status, Actions and Platforms columns. Facebook, Instagram, Facebook Story and Google statuses appear together; primary approval controls are under Actions.
- Caption, schedule and image selection are shared by default. Source AI and media saves synchronize unposted shared Google drafts; meaningful edits require approval again. New Google records explicitly use shared mode.
- Google uses the first image from a shared carousel. A video retains its associated Google still image; a showing's featured image supplies the fallback when no still is available. An MP4 is never used as Google's photo URL.
- The old sharing opt-in checkbox is removed. Optional Google customization can preserve separate copy, time and flyer. Saving in the Google-specific editor records custom mode; unchecking customization in the shared editor restores shared values.
- Existing legacy overrides are classified without rewriting captions, media, schedules, approvals, revisions or provider IDs. Poster resizing/CDN variants are not treated as video-campaign customization.
- Shared saves remain transactional and revision-checked. Provider receipts and ambiguous outcomes still prevent unsafe edits/retries. Incompatible Google content fails validation; it is not silently truncated or published with stale approval.
- Google receives a content-mode metadata column and schema version 2. The metadata migration does not publish, cancel, approve or reschedule posts.

## Verification

- 37 temporary-table workflow assertions plus unchanged-production assertion: default shared edits, automatic source saves, optional customization, image/carousel and video handling, no-op approved saves, stale edits, incompatible captions, rollback, and independent platform guards.
- 19 live read-only rendering assertions; 79 existing Google client/queue regressions; 23 bulk-editor server regressions; JavaScript and PHP syntax checks passed.
- Live browser review confirmed all platform statuses in Status, approval controls under Actions, and sharing controls removed. Save All with no edits reports No changes to save.
- Exact before/after snapshot confirms existing source/Google content, status, schedules, revisions and provider receipts unchanged; only the new content-mode metadata is excluded from this comparison. Existing publishing enablement is unchanged.
- No public test posts were created and no existing posts were reapproved, rescheduled or republished.
- Private originals, candidate files, diffs and preservation evidence: `/home1/anrvxfmy/deploy-backups/roxy-shared-defaults-20261030/`.
- Visual evidence: `output/social-shared-defaults-live.png`.
