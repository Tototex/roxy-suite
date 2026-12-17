# Final Cut 0.13 — focused boss fairness checks

October 30, 2026. No full playthroughs. Changes published to engine.js, app.js, and final-cut.php; production originals backed up at `/home1/anrvxfmy/deploy-backups/final-cut-v013-20261030/`.

## Findings and fixes

The open-room tests in 0.12 did not cover cramped terrain. Auditing real generated layouts found 18 warning configurations without a reachable escape within the two-action windup, across 2,053 threatening configurations. Boss targeting now checks reachable tiles after summoning and preserves a safe destination if the shape would cover them all. The same audit now reports zero blocked escapes. This does not guarantee an escape from combinations with later-moving monsters or from a route the player has already abandoned.

Scream Queen and Director could chain interrupts so a boss never fired an attack. Bosses now gain Composure after an interrupt: the first stun retains its one melee follow-up, and the interrupted pattern advances. Further casts still deal damage or heal, but cannot renew the stun until a boss attack fires or misses. Poison's initial splash also clears Composure, allowing a subsequent stun to cancel lingering ground. Classic rules retain prior behavior.

Composure is saved as an optional boss-only boolean `stunWard`, validated in JavaScript and PHP. Existing saves without it still load. A gold boss outline/label, target explanation, combat log, and persistent visible-boss status line explain it. The status line shows the attack name, actions remaining, green poison ground lifetime, or recovery opening even if another enemy is targeted. Resisted skills no longer falsely log that the boss was stunned.

## Focused encounters

`boss-focus-v013.cjs` runs only individual boss encounters and stops when the boss falls; it never descends. The final matrix contains 45 tactical encounters (five classes × three bosses × three difficulties) and 15 medium encounters using a simple aggressive policy. Prepared builds use the existing tester's level/gear kit, full starting resources, and three tonics. All five classes cleared their nine tactical cases. Strong prepared builds also won the aggressive cases, so this matrix establishes viability and mechanics rather than a difficulty or win-rate estimate. The controller was corrected to avoid walking back into marked danger after initially escaping it.

Scream Queen's tactical cases retained her damage/focus combo, and bosses fired one or two attacks in each fight instead of zero throughout the original sample. Her normal gear effects, health, focus costs, and damage were not increased or reduced. Boss health and damage stats were not inflated.

Hands-on browser checks separately completed the Censor, Horror, and Executive with Scream Queen using prepared synergy gear but 80% starting health, 70% focus, and one tonic. Checked first interrupt, Echo/focus follow-up, intentionally resisted recast, protected beam/sweep dodge, toxic ground expiry, safe recovery, and restored interrupt availability. A blocked wall move correctly spent no turn; the Executive sweep could be escaped via its flank. No app console errors. No floor traversal or full run.

## Verification and evidence

- 1,535 focused JavaScript assertions passed: 61 new Composure/terrain regressions plus the prior 1,474 focused checks. The terrain audit includes 2,053 threatening configurations from 12 generated layouts per boss floor.
- 36 server-side save checks accepted valid Composure/older saves and rejected null/string markers or ordinary-monster Composure. Candidate PHP lint and changed JavaScript syntax checks passed. Validation used synthetic payloads without player-account writes.
- Production route, seven versioned assets, and private guest boundaries verified in `output/final-cut/v013-live-verification.json`.
- Before/after encounter and terrain results: `output/final-cut/v013-before.json`, `v013-after.json`.
- Screenshots: `output/final-cut/v013-scream-composure.png`, `v013-scream-executive-warning.png`.

These bounded tests do not establish the long-run 80/50/20 targets, all possible terrain/enemy combinations, or performance with every equipment build.
