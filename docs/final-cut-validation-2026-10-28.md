# Final Cut prototype validation — October 28, 2026

Live: [Final Cut: The Midnight Lot](https://newportroxy.com/roxy-arcade/?roxy_game=final-cut).

## Result

The playable prototype is deployed and linked from the existing arcade. Live JavaScript, CSS and icon bytes match local source. The live shell returns HTTP 200 and `Cache-Control: no-store, max-age=0, private`. The original arcade page still contains its original game canvas; its leaderboard endpoint returns HTTP 200. The new personal-save endpoint returns HTTP 401 for anonymous callers.

## Automated simulation

`node tests/final-cut/engine.cjs` passes **4,841 assertions**:

- 750 generated floors: 50 seeds × 15 depths. All walkable tiles form one connected map. All loot and exits are reachable. Enemies do not overlap at generation; bosses occur only on depths 5, 10 and 15. Starting supplies exist.
- Seed reproducibility and symmetric line of sight at corners.
- Telegraph/dodge/hit behavior, invalid moves, healing, focus recovery, all five class abilities, all four spells, spell targeting through walls and out of range.
- Talent choices pause play; talents and equipment update combat stats; salvage gives gold.
- Charm spell-power bonuses match the numbers shown in loot comparisons; arcana adds the stated three spell power.
- Boss exit seals, rewards, chapter transitions, final victory, lethal damage, and inactive ended runs.
- Stunt shields cannot be accumulated indefinitely. Field-kit purchases charge gold, spend a turn, and require safety.
- Malformed map, enemy intent and pending-loot saves are rejected.
- Three boss attack patterns, including Executive understudy summons.
- **30 complete legal-action playthroughs**: three seeds for each of five classes in each of two difficulty modes. All reached the final victory. The bot knows the map, aggressively optimizes survival, and may spend thousands of turns exploring; these wins establish viable completion paths, not human balance or run duration.

Raw summaries are written under `output/final-cut/engine-results.json`. The test creates its output directory when needed.

## WordPress and database checks

`tests/final-cut/wordpress.php` passed **25 checks**, first with candidate source and again with the deployed class:

- Valid real-engine payload accepted; malformed map/intent/loot rejected.
- Anonymous reads and writes denied; invalid REST nonce denied.
- First save, subsequent revision, exact JSON/database roundtrip, and non-cacheable response headers.
- Literal apostrophes and backslashes survive WordPress metadata escaping.
- A stale revision returns HTTP 409; a second account has separate data; supplied user IDs do not change the save owner.
- Oversized requests return HTTP 413.
- A second real database connection holding the account lock causes HTTP 503; saving succeeds after release.
- Actual WordPress REST dispatch resolves the new route.
- All test metadata is removed at the end.

The fixture uses two reserved, nonexistent user IDs after checking that neither users nor metadata exist. It does not create accounts, scores, prizes or subscriptions. Existing users and their saves are not used for testing.

The existing arcade score, prize-claim, and monthly-review regression scripts also pass against the candidate loader. The review fixture gained a one-line stub for WordPress's `add_query_arg`, used by the new arcade link. These are synthetic checks; they do not send mail or create real subscriptions.

All three production JavaScript files pass syntax checks. Both production PHP files pass PHP lint. Scoped diffs pass whitespace checks.

## Browser checks

Performed through the in-app Chromium browser, at its normal desktop viewport and a 390×844 phone viewport:

- Inspected the lobby, original illustration, class cards, dungeon, gear panel, event log, map fog and minimap.
- Selected classes and difficulty, started runs, moved using keyboard and phone directional controls, equipped a prop trunk item, and used class abilities.
- Reloaded a guest run and verified retained class, floor, health, focus, gold and turn.
- Exported a real browser save, validated it with the simulation, imported a compatible save through the native file chooser, and continued it.
- Used valid review saves to inspect final-boss telegraphs and summons, cast Freeze Frame and observe damage/stun, resolve a level-up talent choice, and inspect death/victory screens and recorded run history.
- Tested the cloud-save browser flow against a local mock: automatic acknowledgment, explicit HTTP 503 failure with local backup retained, HTTP 409 conflict, conflict persistence across reload, and successful explicit device-save resolution.
- Verified live class selection and Matinee stats, live Deadeye combat/XP/gold, live reload persistence, mobile layout, and the real WordPress login redirect back to the game.
- No JavaScript warning/error entries were reported during the final local review-state and live-gameplay checks. Simulated failed save requests were intentional QA cases.

Screenshots: `output/final-cut/live-home.png`, `live-gameplay.png`, and `live-mobile.png`.

## Deployment and recovery

Production arcade loader matched the inspected local baseline before changes:

`e2f9ceaead37b6ebe3c4c1b38d5c130568cd803aebbb1646c335d7964fddab4b`

The exact original was backed up and verified at:

`/home1/anrvxfmy/deploy-backups/final-cut-20261028/roxy-arcade.php.original`

The new `final-cut/` directory was installed and compared first. The six-line arcade loader/link change was then switched into place. WordPress confirms `Roxy_Final_Cut` loads. A trailing carriage-return-only line from the Windows shell made the initial deployment wrapper exit nonzero after it printed completion; a subsequent independent check confirmed the backup, deployed class, file hashes, served assets, public pages and database fixture all pass. The rollout was not repeated.

Deployed loader SHA-256:

`b976557f0453954ced7eac0904bd2a9cf3e13a40e9a9362cc5fe9cad07c9f582`

The final charm display/effect correction changed only `engine.js`. Its previous deployed bytes are retained as `engine.js.before-charm-fix` in the same backup directory; the replacement was installed after checking that previous hash. The final served engine matches tested source at SHA-256 `3f56a72501df9a414b0e94b10ca3950081067f43ecc6d9f79ea2c2ffb827a86f`. A fresh live reload and focus-recovery turn passed afterward.

Rollback consists of restoring only the saved original arcade loader. That removes the link and route registration; the new assets can remain inert for later review. Personal save metadata can be retained so a later re-enable preserves progress. Do not restore unrelated plugin files.

Existing unrelated worktree edits were preserved. No commit or GitHub push was made.

## Limits

This is a proof of concept. Human difficulty/pacing tests, physical Android/iPhone and Safari tests, full keyboard/screen-reader accessibility certification, app-store packaging, offline installation, cloud-account recovery UX beyond the current login/backup flow, deeper item synergies and longer-term content balance remain future work. The real browser login form was not completed with an actual customer's credentials; account isolation, nonce handling and persistence were tested through WordPress and its database, with the client success/failure flow exercised separately. Personal saves are not trusted competitive scores and the game is not connected to prize awards.
