# Final Cut 0.14 — full-run audit and difficulty points

Published October 30, 2026. User explicitly reauthorized full attempts and requested Luna testing. Shipped changes: difficulty scoring, record conversion, explanatory UI, and a modest level-based Stunt shield improvement.

## Scoring

Matinee awards 1× base points, Midnight 2×, and Premiere 3.5×. The multiplier applies to the whole total: eligible kills, boss milestones, cleared scenes, turn pace, and victory. Deaths retain their multiplied score; practice takes remain excluded from public scores.

New records carry `scoringVersion: 2`. Client migration adjusts old records, recent results, and class best scores once. Metadata marks the conversion and individual record markers prevent double conversion in mixed backups. Progress counts, run IDs, sound preferences, and the take itself remain intact. The server derives new posts from the saved final take; old public board rows are converted on read and normalized before personal-best comparisons. No production-wide profile rewrite or board reset was performed.

Difficulty selectors, the running score, the end screen, and record help explain the multiplier. Pace columns explicitly describe base points. JavaScript and PHP accept the same new record shape and score bounds.

## Validation

- 64 exact scoring/migration assertions: all four rules generations, death/victory, all three modes, zero-score deaths, reward caps, mixed history, class bests, and idempotence.
- All 1,535 existing focused JavaScript assertions passed.
- 59 additional Stunt shield checks cover thresholds, the cap, no stacking, no extra healing/focus, classic compatibility, and the level-one casting preview.
- 83 server checks: exact JS/PHP score/record parity, valid new records, practice exclusion, old/new history, idempotent public-board conversion, and hidden private identifiers. Candidate PHP lint and JavaScript syntax checks passed. Server checks used synthetic payloads and an in-process option filter; they did not modify real accounts or the scoreboard.
- Browser confirmed synthetic old scores display as 1,000 / 2,000 / 3,500, and remain unchanged after reload. No app console errors. Screenshot: `output/final-cut/v014-score-multiplier.png`.
- Production route and all seven versioned assets match local bytes; guest save/testing boundaries remain private. Report: `output/final-cut/v014-live-verification.json`.

Only engine.js, app.js, and final-cut.php were deployed. Originals and guarded candidate files are under `/home1/anrvxfmy/deploy-backups/final-cut-v014-20261030/`. No commit or push.

## Luna playthrough method

Luna owns `tests/final-cut/luna-v014-playtests.cjs` and updated the existing tactical controller in `balance.cjs`. The batch uses five fixed seeds (14001–14005) per class and difficulty, 75 attempts total. Attempts end on death or victory, with a 2,400-turn safety limit. Full action replays and per-class/difficulty results are retained in `output/final-cut/luna-v014-playtests.json`.

Corrections to the test controller included dropped-equipment pickup/full inventory handling, respecting boss Composure, movement safety, and reacting to visible threat tiles even when their source enemy is hidden, matching the game's display. Permanent per-tile dodge suppression was replaced with short-cycle handling. Potion decisions now also account for imminent visible damage. Earlier controller passes are diagnostic artifacts, not independent balance samples.

## Paired balance check

Stunt's five medium deaths were on floors 10–15, with no tonics remaining, despite 361 Second Take casts and 354 primed hits in that baseline. The fixed six-point shield lost relative value as incoming hits grew. Second Take now grants six shield plus one for every three levels gained, capped at nine: levels 1–3 give six, 4–6 seven, 7–9 eight, and 10+ nine. It refreshes rather than stacks. Starting health, skill damage, focus cost, and boss stats are unchanged; rules 1/2 retain eight shield. Runtime class/passive descriptions and combat logs show the actual amount.

Luna repeated the identical 75 seeds using the unchanged corrected driver after the shield change. Overall wins changed from 19/25 to 20/25 easy, while medium stayed 13/25 and hard stayed 4/25. Stunt improved from 3/15 to 4/15 wins, all in easy mode. Two prior easy deaths became victories and one prior easy victory became a floor-15 death, demonstrating the small sample's sensitivity to changed action/RNG paths. The result supports a contained late-survival improvement, not a proven medium/hard solution.

Final wins, out of five attempts per cell:

| Class | Easy | Medium | Hard |
|---|---:|---:|---:|
| Stunt Double | 4 | 0 | 0 |
| Illusionist | 4 | 4 | 1 |
| Noir Detective | 4 | 1 | 0 |
| Scream Queen | 5 | 3 | 0 |
| Director | 3 | 5 | 3 |
| Total | 20/25 (80%) | 13/25 (52%) | 4/25 (16%) |

The full final batch had no timeouts. All 75 replays, totaling 86,387 actions, re-executed with zero invalid actions or states and zero attempts to re-stun a composed boss. A representative win per class has valid serialized/restored checkpoints on floors 5, 10, 15, and at victory. No reproducible unfair engine defect was found. Earlier driver deadlocks and danger mistakes were corrected in the test harness rather than disguised as gameplay failures.

These are scripted outcomes, not measured human win rates. Aggregate results are close to the requested 80/50/20 targets, but class results differ substantially. Stunt remains weak in this controller on medium/hard; Director performs much better. The heuristic's routing, gear choices, and extra turns under reinforcement pressure limit what can be concluded. No further changes were made just to force five-seed class counts toward target.

Artifacts: `output/final-cut/luna-v014-before-shield.json` and `luna-v014-playtests.json` retain paired raw runs and full action replays. The shield-only follow-up was guarded and backed up separately at `/home1/anrvxfmy/deploy-backups/final-cut-v014-shield-20261030/`. Browser confirmed level-four Second Take grants seven shield, the casting preview shows six, and the score shows 2×; screenshot `output/final-cut/v014-stunt-shield.png`. No app console errors.
