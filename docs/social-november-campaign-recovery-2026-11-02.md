# November Campaign Draft Recovery

## Findings

- Twelve published showings cover Cat In The Hat on November 6-8 and 13-15, and Hunger Games, The: Sunrise on the Reaping on November 20-22 and 27-29.
- Only the first Cat In The Hat campaign existed: five drafts in Needs Review because the showing descriptions were blank and automatic film identification was ambiguous.
- Copied showings fired `save_post` before `_roxy_start` was copied, so no later campaign generation occurred.
- The inverted inventory title `Hunger Games, The` caused caption title validation to reject the natural film title.

## Scoped Fixes

- Queue deferred campaign generation when a published showing's start metadata is added or updated. Existing post keys retain idempotence and ready/manual/approved posts remain protected by Store.
- Preserve the intended weekly mix of two video slots and three poster slots; automatic Hangar assignments no longer overwrite every poster slot with video.
- Automatically select MP4 assets rather than MOV files.
- Render inverted inventory titles naturally in AI captions without renaming showings or weakening title validation.
- Added confirmed film references from the official Warner Bros. movie site and Lionsgate's film announcement. Existing references were retained.

## Draft Preparation

- Four campaigns, five drafts per campaign, Monday/Wednesday/Friday/Saturday/Sunday at 10 AM local time.
- Facebook and Instagram share each source draft; Google receives a linked shared-caption/shared-time draft with the film poster, including when Meta uses video.
- No approvals or publishing actions are part of this recovery. The November 2 introductory draft retains its original time even though that time has passed; review before approval.
- Cat studio MP4s: 316881, 282291, 310402, 319351.
- Hunger Games studio sources: 305551 (trailer), 318754 (Glory spot). Private MOV sources are converted to H.264/AAC MP4 before assignment.
- The wide Hunger Games trailer was letterboxed onto a 1080x1920 canvas without cropping; all six unique assigned videos are vertical H.264/AAC MP4 files. Separate Facebook video Stories are enabled on all eight video drafts.

## Verification

- Eight lifecycle regression checks passed, including duplicate-event suppression, five-post creation, two-video/three-poster balance, and MP4 selection.
- Film context suite: 17 checks. Film-reference suite: 8 checks plus 3 inverted-title checks. AI preview/retry suite: 25 checks.
- Private deployment backups and draft snapshots: `/home1/anrvxfmy/deploy-backups/social-campaigns-20261102`.
- Deployed only Campaigns and AI files, using one persistent SSH connection. Existing unrelated working-tree changes were not deployed.
- Final checks: 20 ready-caption Meta drafts (8 video, 12 image), 20 linked shared Google drafts, all unapproved. Existing unrelated content, statuses, schedules and remote IDs matched their pre-work snapshots.
