# Meta production launch and live validation - October 23, 2026

Latest outcome (October 25): found and disabled Meta's separate Reel-to-Story
automatic sharing preference. Native and actual website publishing comparisons
then produced no unwanted photo cards. See the final section for evidence.

## Scope

Launch the existing Roxy Meta app, test actual public visibility and video
Stories, and leave the existing upcoming publishing queue unchanged. No runtime
publisher changes or queue migration were deployed during this investigation.
One persistent SSH connection was used for all server operations.

## Production launch

- Meta app: Roxy Theater Suite, `1079033034712744`.
- Page: `297533574006330`; Instagram: `17841405422073898`.
- The app was unpublished/in development before this session.
- Published the integration-specific privacy/data-deletion notice at
  https://newportroxy.com/roxy-social-privacy/ (WordPress page `31842`).
- Updated the app privacy and deletion URLs, removed the placeholder Facebook
  Terms URL, and completed Meta's Publish action.
- Meta displayed "Your app was successfully published" and the Published state.
- Instagram connection lookup still succeeded after publication. An Instagram
  publishing test was not performed in this session.

App development mode is a documented visibility restriction. Its presence is a
credible explanation for administrator-only visibility, but these tests do not
quantify how much past organic reach was lost or prove a future reach recovery.
Public accessibility is not a guarantee of distribution to every follower.

## Live test matrix

| Test | Publication | Observed result |
| --- | --- | --- |
| Photo through actual Roxy publisher, row 221 | Photo `1812352634229404` | Visible logged out, Shared with Public; no extra Story observed |
| Short MP4 through actual `/videos` route, row 222, Story disabled | Video `1482298540627682` | Visible and playing logged out; unwanted six-second photo Story created |
| Long MP4 with direct Stories enabled, row 223 | Video `1504070354886762` | Three direct video Stories succeeded, plus an unwanted photo Story |
| Same short MP4 through dedicated `/video_reels` route | Reel `3544904352335625`, post `1812358864228781` | Published/ready, public and playing logged out; unwanted six-second photo Story also created |

The long clip produced Story videos `1119533267725290`, `1114721277634609`,
and `1704453284685505`. Meta Business Suite labeled them Video (59, 59, and
32 seconds). A preview was actively playing with advancing time and decoded
video dimensions. These are genuine videos, unlike the extra photo cards.

The unwanted card from the short baseline linked to its Reel and displayed a
still thumbnail with View reel/No sound. It was created despite the test row's
`publish_facebook_story=0`. The long-video test and dedicated Reels test each
created another six-second Photo entry in Business Suite.

## Story investigation

- Page Settings > Posts > Always share posts to story was already off.
- Desktop Reels/Stories/Media settings did not expose another relevant enabled
  automatic Story-sharing control; unrelated settings were left unchanged.
- Both legacy video and dedicated Reels APIs reproduced the unwanted card.
  Replacing `/videos` alone is therefore not a demonstrated fix.
- The Page `/stories` API returned only the deliberate video Stories, not the
  unwanted reshare cards. An empty response does not establish their absence.
- A native Meta composer comparison was attempted, but local file upload was
  blocked by the browser extension's file-access setting. No permission changes
  were made and the empty composer was discarded without creating a post.
- No unverified `no_story` or other undocumented parameter was added to runtime
  publishing; suppressing the intended feed post would be unacceptable.

The extra-card problem remains unresolved. Next isolation steps are checking the
Page's mobile Reel-to-Story preference and completing a native composer video
comparison. Do not report all Story behavior fixed or migrate the queue based on
the production launch alone.

## Cleanup and retained verification items

- Rows 222 and 223 were removed through the existing lock-protected publisher
  removal method. Both returned success/status removed, with their recorded
  Facebook and direct Story IDs cleared.
- Photo row 221 and the dedicated short Reel were intentionally retained for
  the owner's independent public-viewer verification, then deletion.
- After source removal, Business Suite showed only the six-second photo card
  associated with the retained dedicated Reel; the two baseline cards and all
  three deliberate video segments were no longer listed. The retained card is
  intentionally left for owner verification and deletion with the short Reel.
- Reused source media attachments were not deleted.
- All private helper scripts/manifests are outside the public web root under
  `/home1/anrvxfmy/deploy-backups/roxy-meta-production-20261023-tests`.

Public verification links:

- https://www.facebook.com/photo/?fbid=1812352634229404
- https://www.facebook.com/reel/3544904352335625/

The existing drafts, approvals, captions, dates, and next-week scheduling were
not edited by these tests. Test publications were Facebook-only and clearly
labeled ROXY PUBLISHING CHECK.

## Subsequent queue and default audit

At the owner's request, audited the live queue later on October 23:

- Nine upcoming posts (October 24 through November 1), all approved for both
  Facebook and Instagram, with no recorded remote publication IDs/errors.
- All nine selected public media URLs returned HTTP 200.
- The three future videos, rows 200/202/203, still had direct Facebook Stories
  disabled. Enabled that preference under each row's publishing lock, preserving
  captions, media, dates, and approvals. Only the preference and update timestamp
  changed. Full before/after evidence is in the private deployment backup folder.
- Verified all three checkboxes selected and Facebook Story: Scheduled in the
  live WordPress approved-posts screen.
- Deployed Store/Admin/Publisher hashes match local source. New generated video
  drafts, video imports, and the manual editor default direct Facebook Stories
  on; image posts do not use this video-only Story feature.
- Video tools were available, all three source files readable, and durations
  probed successfully (15.015, 58.934, 58.934 seconds). The periodic publishing
  worker was scheduled.
- Created disposable Facebook-only row 224 from row 202 without supplying a
  Story preference. It defaulted on and successfully published the normal video
  plus two direct video Stories (`1105856602154375`, `1675508417425904`). Meta
  labeled them Video, approximately 59 seconds and 1 second; the current 58-second
  segmentation policy produces a short trailing segment for this near-minute
  source. The main Story preview played with advancing time and decoded video.
- The unwanted six-second Photo card also reappeared. Successful direct Stories
  do not solve the separate automatic reshare-card problem.
- The October 26 horizontal trailer has an Instagram 9:16 advisory in the UI;
  its approved media was not replaced. No fresh Instagram publish test was run.
- Earlier retained photo/Reel tests were deleted after owner verification.
- Row 224 and its direct Stories were subsequently removed successfully through
  the normal publisher; status removed, remote IDs cleared, no removal error.

## October 26 format fix and Instagram live tests

- Replaced row 202's horizontal trailer with the existing row 203 vertical
  version using `Store::update_imported_media`. Verified attachment metadata
  1080x1920, readable file, unchanged caption/date/approval, and Story flag on.
  The live approved-posts page no longer displays the Instagram format warning.
  Before/after rows are saved privately as `oct26-before.json`/`oct26-after.json`.
- Instagram-only photo test row 225 published successfully:
  media `17976095553153952`, https://www.instagram.com/p/De21Er6mGbV/ .
- Instagram-only video test row 226 entered normal processing on its first
  attempt, then the existing scheduled retry published it successfully:
  media `17920399101242178`, https://www.instagram.com/reel/De21HCcgUp4/ .
- Graph readback identifies the photo as IMAGE/FEED and the video as VIDEO/REELS.
  Both appear in Meta Business Suite. The Reel preview decoded at 720x1280 and
  played with advancing time (59.049-second duration).
- API removal of both Instagram tests returned false. Do not report them deleted
  or clear their remote identities without verified removal. Meta's UI offers
  permanent deletion; an action-time confirmation was requested for both tests.
- Inspected native Meta reuse routes without publishing duplicates: the clip
  builder offers independent Reels/Stories choices; the full-video crosspost
  composer exposes Feed/embedding controls but no automatic-Story preference.
  Both inspected composers were discarded without creating posts.
- Read the documented Page `/settings` edge successfully. It returned general
  Page settings, not an automatic Reel-to-Story control. No settings were changed
  through this API and no undocumented parameters were deployed.
- Native video upload comparison remains pending browser file-upload permission;
  the owner was asked to enable local-file access for the Chrome extension.
  The unwanted six-second photo-card issue remains unresolved.

## October 25 Instagram test cleanup

The owner confirmed permanent deletion of both Instagram test posts. Selected
only media IDs `17920399101242178` and `17976095553153952` in Meta Business Suite,
confirmed its two-post deletion dialog, and reloaded the published list. Both
exact IDs and test captions were absent while ordinary October 23-25 posts
remained. No scheduled posts were changed. WordPress test-row removal metadata
was not reconciled in this browser-only cleanup.

## October 25 automatic photo Story fix

After the owner enabled Chrome local-file uploads, used Meta Business Suite's
regular Reel composer with the same 15-second MP4 used in the earlier API tests.
Facebook was the only destination; no scheduled campaign item was altered.

The final Share screen exposed **Share to Facebook Story**, enabled by default.
This is distinct from Page Settings > Posts > Always share posts to story, which
had already been off. Turning the Reel switch off opened a dialog with two
choices: Don't share this post and Stop sharing all posts. Selected **Stop sharing
all posts** and confirmed. The Reel switch then read off.

Validation:

- Baseline active Stories list was empty.
- Native test Reel `1088078317373538` published after Meta's copyright check
  reported no issues. No Story was created.
- Created website test row 227 through actual Store/Publisher methods with the
  separate Facebook video Story default enabled. Normal video
  `4464647903851457` published, followed by direct video Story
  `1814987359629998` (Story post `1130437746347630`). No publish error occurred.
- Meta's refreshed active Stories list contained exactly one Video (16 seconds)
  and no Photo entries. Its preview played with advancing time, decoded video
  dimensions, and duration 15.056 seconds. Both native and website test Reels
  appeared in the published-posts list.
- The Graph Stories readback identified that sole direct Story as video. The
  Business Suite UI check remains necessary because auto reshare cards were not
  returned by the Stories API during earlier tests.

This resolves the reproduced extra photo-card behavior in both tested routes
without changing plugin endpoints, suppressing Feed posts, or disabling direct
video Stories. Existing upcoming dates, captions, media, approvals, and explicit
video Story preferences were not changed by this fix. All prior notes describing
the extra-card issue as unresolved predate this successful comparison.

Private state and cleanup evidence: `oct25-story-validation.json` and
`verify-auto-story-disabled.php` in the existing outside-web-root test folder.

Cleanup completed: Publisher removed row 227's normal video and direct Story,
and Graph confirmed deletion of the exact native test video. Refreshed Meta
lists showed neither comparison caption and no active Stories. Reconciled the
previously UI-deleted Instagram test rows 225/226 under publishing locks: both
now status removed, remote IDs cleared, and no residual removal error.

## October 26 automatic Story comparison

At the owner's request, compared the same 15-second Wildwood MP4 through
Meta's native Reel composer and the actual website publisher. Scheduled items
were not edited. Temporarily enabled the native composer preference Always
share stories; restored Stop sharing all posts afterward and verified the
Share to Facebook Story switch off. The restoration composer was not published.

- Native test Reel: `1767651121935168`.
- Website test: row `232`, Facebook video `1392133053001720`, posted successfully
  with `publish_facebook_story=0` and no direct Story state.
- Meta's refreshed active Stories list showed two new Photo / 6 seconds items
  at 9:53 PM Pacific, plus the pre-existing 59-second Street Fighter video Story.
  This reproduces the unwanted photo-card behavior even for a native Meta upload.
- Opened automatic Story `1387586279822216`; its preview was a still Reel card
  with a play graphic, not an embedded video. The rendered page had no video
  elements or iframes. The Graph Stories edge omitted both automatic cards.
- There was no separate image-versus-video option in the automatic-sharing
  dialog, only Share this story / Always share stories. This test did not establish
  a way to turn the automatic cards into standalone video Stories.
- Removed the website test with Publisher::remove_published and the exact
  caption-verified native test with Graph DELETE (success). Fresh Meta Stories
  showed only the original 59-second video Story; no six-second photo cards.
- The saved snapshot of all existing approved/publishing/draft rows compared
  unchanged after test publication and cleanup. Website test row 232 is removed,
  remote ID cleared, no error. No production source changes were needed.

Recommendation: retain direct video Stories and keep automatic Reel reshares
off. Evidence is saved locally in Temp as
`roxy-automatic-story-comparison-20261026.png`,
`roxy-automatic-story-card-20261026.png`,
`roxy-auto-story-restored-off-20261026.png`, and
`roxy-automatic-story-cleanup-20261026.png`. The private server helper/manifest
are `automatic-story-comparison.php` and `automatic-story-comparison.json` in
the existing outside-web-root test folder.
