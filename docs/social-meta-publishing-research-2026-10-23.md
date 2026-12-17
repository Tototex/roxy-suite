# Roxy social publishing investigation - 2026-10-23

Production follow-up: the app was subsequently published and new photo/video
tests were visible logged out. Both tested Facebook video upload routes still
created unwanted photo Stories. See
[the production validation record](social-production-validation-2026-10-23.md).
The investigation below describes findings before that launch.

## Recommendation

Use Meta Business Suite's composer for urgent event promotions while public
visibility and unwanted Stories are investigated. Preserve Roxy's draft creation,
film schedules, media selection, and approvals. Add a publishing workflow alongside
the current one rather than replace the entire social module.

There is a concrete configuration problem to address first: the Meta app used by
the live site is still in development mode and is unpublished. This is the
strongest explanation found for photo posts receiving views from only the
administrators. It has not yet been confirmed by a before/after production test.
Changing the scheduler alone would not remove this app restriction.

This investigation was read-only on the website and Meta. No posts, approvals,
publishing settings, credentials, or scheduled jobs were changed.

## Confirmed account findings

The following were read directly in the authenticated Meta and WordPress screens:

| Check | Observed result |
| --- | --- |
| WordPress Meta connection | App ID `1079033034712744` |
| Meta developer app | Roxy Theater Suite, same App ID |
| Meta app list | `Mode: In development` |
| App dashboard | `Unpublished App Publish Status` |
| App launch checklist | Privacy policy URL requirement; Publish button disabled |
| App basic settings | Privacy policy URL empty |
| App basic settings | Terms of Service and data-deletion URLs point to `https://www.facebook.com/`; replace these placeholders with appropriate Roxy information before production |
| Page Story settings | Story audience is Public; the displayed controls cover replies, sharing by viewers, and archiving, with no automatic-post-to-Story control shown |

Earlier checks showed a clean Page status, no restrictions, and active
recommendations. Those checks did not establish that the developer app was live.
The previous conclusion that this was probably only a distribution or measurement
issue was incomplete.

Meta documents that data generated in development mode, including test posts, is
visible only to app role users. It also says that development data can become
visible to non-role users after switching to Live. Review obsolete/test posts
before launching the app. The app's production checklist and permission needs
must be satisfied; changing a post's audience is not a substitute.
[Meta app modes](https://developers.facebook.com/documentation/development/build-and-test/app-modes).

Account evidence can be reviewed in the
[app list](https://developers.facebook.com/apps/) and the
[Roxy launch checklist](https://developers.facebook.com/apps/1079033034712744/go_live/).
These links require the account's existing access.

## What the current code does

Reviewed the local social module, including existing uncommitted changes, without
modifying its runtime code.

| Destination | Current behavior |
| --- | --- |
| Schedule | WordPress waits until `scheduled_for`, then queues an immediate publish request |
| Facebook text/link | `POST /{page-id}/feed` |
| Facebook single photo | Immediate `POST /{page-id}/photos` |
| Facebook multiple photos | Upload unpublished photos, then create a feed post with `attached_media` |
| Facebook video | Immediate `POST /{page-id}/videos`; does not use the dedicated Reels upload flow |
| Instagram | Create media container, poll processing, then call `media_publish` |
| Explicit Facebook video Story | Re-encode into segments of about 58 seconds, upload through `video_stories`, finish publication separately |

There is no `scheduled_publish_time` handoff today. The runtime does not call
`photo_stories`. A returned object ID is treated as successful publication; the
code does not establish that an unrelated, non-role viewer can see the result.

Other findings to carry into an implementation:

- Requests use unversioned Graph URLs. Select and centralize an explicitly tested
  API version when changing publishing flows.
- Single-photo captions currently use `message`; the photo reference marks this
  deprecated in favor of `caption`.
- Single-photo responses contain a photo ID and a Page post ID. The publisher
  stores `id` in `facebook_post_id`; a future reconciler should preserve the media
  ID and canonical Page post ID separately. This is a tracking issue, not evidence
  that it caused the reach failure.
- Existing locks and recorded destination IDs help prevent duplicate publishing.
  Preserve that behavior in a new route.

Relevant implementation locations:

- `includes/modules/social-publisher/includes/class-roxy-social-publisher.php`:
  `publish_due`, `publish_row`, `publish_facebook`, `publish_facebook_album`.
- `includes/modules/social-publisher/includes/class-roxy-social-facebook-stories.php`:
  `publish` and its separate Story upload state.
- `includes/modules/social-publisher/includes/class-roxy-social-meta.php`:
  connection and credential verification.

## Supported scheduling versus the Planner interface

Facebook documents scheduled Page feed posts using `published=false` and
`scheduled_publish_time`, with a supported window of 10 minutes to 30 days in
the current Posts guide. Uploading a photo alone is not the same as creating a
scheduled feed post. For attached photos, the photo reference documents staging
the media and creating the scheduled feed post. These requests still originate
from our developer app.
[Page posts](https://developers.facebook.com/documentation/pages-api/posts),
[Page photos](https://developers.facebook.com/docs/graph-api/reference/page/photos/).

Meta's Reels collection lists `DRAFT`, `SCHEDULED`, and `PUBLISHED` states. A
Facebook Reels scheduling implementation needs an account-level proof of the
required parameters, supported time window, processing state, and Planner
visibility before offering the option to staff. The general Reels guide alone
does not establish all of those details.
[Meta's Facebook API collection](https://www.postman.com/meta/facebook/documentation/r56bjfd/facebook-api?entity=request-23987686-a9ea20fe-d410-4804-8bbe-5cc5985e9443),
[Reels publishing guide](https://developers.facebook.com/documentation/video-api/guides/reels-publishing).

Instagram's documented flow creates a container and separately publishes it;
unpublished containers expire after 24 hours. Its guidance expects applications
that schedule posts to manage the publication timing. No universal public
Business Suite Planner handoff for Instagram, Facebook posts, and Stories was
found. Do not design a single "send everything to Planner" operation on the
assumption that Business Suite's internal features are all public API features.
[Instagram publishing](https://developers.facebook.com/documentation/instagram-platform/content-publishing).

An API scheduling response also does not prove that the item is visible and
editable in Business Suite's Planner. Verify both the remote object and the
actual account UI in a proof of concept.

## Blank six-second Stories

The user's observed trigger is website publication. Treat that as a reproduction
condition. The source-code audit does not establish which Meta operation creates
the extra photo Story, and changing app mode has not been shown to fix it.

Meta has separate photo and video Story endpoints. Its Page Stories listing can
return the Story post ID, media ID, media type, and creation time. A diagnostic
should correlate these with each feed publish and each deliberate video Story,
then verify playback on Facebook as well as the recorded IDs.
[Page Stories API](https://developers.facebook.com/documentation/video-api/page-stories-api).

Do not blindly add `no_story=true`. In the photo reference it suppresses the
automatically generated News Feed item; in the video reference it suppresses the
feed/timeline item. These descriptions do not document a switch for the separate
24-hour Story surface. Using it on the visible post could defeat the purpose of
publishing the promotion.
[Page photos](https://developers.facebook.com/docs/graph-api/reference/page/photos/),
[Page videos](https://developers.facebook.com/docs/graph-api/reference/page/videos/).

## What other publishers report

These are community reports, not proof about Roxy or substitutes for Meta's
technical documentation:

- A 2025 discussion describes API posts visible to administrators while manually
  published posts were public. Several commenters reported that making the app
  live resolved visibility; other commenters continued to have problems.
  [Discussion](https://www.reddit.com/r/facebook/comments/1lc8oko/posts_published_on_a_facebook_page_via_the_pages/).
- Another report describes 0-10 impressions through a custom API scheduler versus
  hundreds through Facebook's UI; a later commenter identified an unpublished app
  as their likely cause. This is a symptom report, not evidence of a universal API
  reach penalty.
  [Discussion](https://www.reddit.com/r/webdev/comments/10cwuci/i_have_noticed_that_facebook_posts_posted_via/).
- An older report describes API-scheduled photo posts that published but were
  absent from Business Suite's scheduled view. This supports testing UI visibility
  rather than promising it from a successful API response.
  [Discussion](https://stackoverflow.com/questions/75111342/page-posts-scheduled-via-graph-api-do-not-appear-in-meta-business-suite).
- Publishers have also reported unwanted automatic Stories inside Business Suite,
  including a sharing setting that re-enabled itself. One thread reports success
  after using the "only once" choice, but this is an unverified workaround for our
  Page. Native Meta publication should therefore also be checked for extra Stories.
  [Discussion](https://www.reddit.com/r/facebook/comments/1hco0vs/unintended_story_publishing_meta_business_suite/).

No evidence reviewed establishes that all correctly configured API publishers
receive lower reach, or that any particular paid scheduler would fix this Page.

## Options

| Option | Benefit | Limitation | Assessment |
| --- | --- | --- | --- |
| Correct the existing app and improve direct publishing | Retains automation and existing draft workflow; addresses a documented visibility restriction | Requires production setup and public-viewer validation; Story behavior still needs isolation | First technical fix to validate |
| Add Meta-side Facebook API scheduling | Meta owns the publication clock for supported Page post formats | Same app restrictions; Planner visibility and Reels behavior need proof; no universal Instagram/Story handoff | Useful optional backend after a proof of concept |
| Add an assisted native Meta workflow | Roxy prepares copy/media; staff or an authorized browser session schedules in Meta's composer | Requires a logged-in browser or a person; WordPress alone cannot use the native composer as a background API | Best immediate route for urgent events and a useful permanent option |
| Use an established external scheduler | Another vendor manages connections, scheduling, and support | Adds cost and another queue; usually still uses Meta APIs; reach/Story fixes are not guaranteed | Optional fallback, not the first rebuild choice |
| Replace the entire social plugin | Can redesign everything together | Discards working film context, media handling, approvals, and retry protection without solving an unpublished app by itself | Not justified by current findings |

## Proposed side-by-side implementation

Keep the current editor and add an explicit publishing method per draft, with
destination-specific ownership. A post being handled in Meta must not also be
eligible for the Roxy direct worker for that same destination.

For the native Meta workflow, provide the caption, ordered media downloads, local
scheduled time, and an Open Meta button. Record whether the post is prepared,
scheduled in Meta, or published, together with verified remote IDs/permalinks.
A plain Meta share link cannot attach all media and create a scheduled post.
Browser assistance must check the actual composer preview and schedule result.

For Facebook API scheduling, stage media, create the scheduled Page post, read
back its timestamp/status, and verify the item in Planner before marking it
handed off. Preserve uncertain outcomes for review instead of falling back to a
second publication route. Meta owns subsequent timing/content changes for an
item handed off there unless a supported, explicit synchronization operation is
implemented.

Use independent state for Facebook feed/Reel, Instagram, and each Story segment.
One destination may be delegated to Meta while another stays with Roxy, but each
must have exactly one publishing owner. Save timezone and UTC timestamps, preserve
manually edited captions, and reconcile existing remote IDs during migration.

## Validation before changing the live queue

1. Complete the app's actual production requirements with appropriate Roxy URLs
   and permissions. Review old development posts before exposing the app's data.
2. Confirm one genuine photo promotion can be seen by an account with no app role
   or Page management access. An administrator's view and a successful API ID do
   not establish public visibility.
3. Prove a scheduled Facebook photo post exists remotely with the intended local
   time, appears in Planner, and publishes once. Test multiple images separately.
4. Compare the existing video route, dedicated Reels route, and native composer
   using approved promotional content. Check each for unexpected photo Stories.
5. Test a deliberate video Story independently, verify `media_type=video` and
   playback, then test a long video split into consecutive segments. Keep MP4 as
   the cross-platform delivery format.
6. Test rescheduling, caption edits, cancellation, partial platform success, and a
   lost response. A retry must not duplicate already accepted remote content.
7. Compare organic viewers and interactions at similar ages and content types.
   Exclude paid results. The boosted post is useful operational evidence, but no
   longer a clean reach experiment; Reach values that conflict with unique
   viewers should not drive a causal conclusion.

The immediate product decision is an additive Meta workflow, backed by a
production-ready app and public visibility tests. A full rewrite can wait until
these narrower checks show what actually needs replacing.
