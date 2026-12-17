# Draft Approve All

Added Approve All beside Save All in the Drafts filter. It submits editable source drafts sequentially through the existing nonce-protected unified approval endpoint, including the current caption, schedule, media and selected destinations. Other statuses and historical Meta posts with remaining Google drafts are excluded. No provider publish request is made by the button itself.

The confirmation shows the draft count. Existing per-post transactions and revision checks remain in force. Failed validations stay unapproved with a per-row explanation; successful rows are excluded from retries. Previously approved posts and their schedules are not modified.

Validation:
- `node tests/social-approve-all-browser.cjs`: passed confirmation/cancellation, draft-only scope, shared edits and selected platforms, schedule preservation, partial failure and retry checks.
- Existing bulk editor server regression: 23 checks passed using the candidate admin renderer.
- Live PHP syntax check and Drafts page rendering passed; one Approve All control present.
- Complete source and Google queue snapshots before and after deployment were identical. No real drafts were approved during testing.

Only the admin renderer and bulk editor JavaScript were deployed. Private backup: `$HOME/deploy-backups/social-approve-all-20261104`.
