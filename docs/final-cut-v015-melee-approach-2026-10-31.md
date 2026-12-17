# Final Cut 0.15 — melee approach timing

Published October 31, 2026. Only engine.js and app.js changed. No ready-to-strike warning was added. The help entry briefly explains approaching versus guarding.

When the player makes an actual movement step from outside an ordinary melee enemy's one-tile reach into adjacency, that enemy can strike immediately. This replaces its normal action, increments its phase once, and emits its existing attack effect. It cannot also move or start another attack that turn. Stunned enemies remain unable to strike; existing queued attacks keep their original target/countdown rather than receiving another hit.

The prior hero position is passed transiently to the enemy turn only for a movement step. Guarding, failed moves, menus, gear changes, and stairs cannot accidentally trigger it through a stale last-action field. No save schema changed.

Enemies that approach an unmoving hero retain their existing behavior: ordinary melee foes spend their turn moving adjacent. Continuing to guard retains the normal windup and reduces the eventual hit. Fast variants retain their existing movement/strike budget and receive at most one contact strike when the hero approaches. Bosses, ranged enemies, the ghoul's extended reach, and rare special windups are excluded. Classic rules 1/2 retain prior timing.

## Checks

154 new focused assertions cover ordinary contact strikes, one-turn movement accounting, valid saves, guard-and-approach, eventual guard mitigation, ranged/reach/boss/rare windups, fast enemies without extra hits, stunned enemies, existing committed targets, blocked moves, and classic compatibility. Comparisons against the actual 0.14 engine verify matching state and effects for ranged/reach attacks and all three phases of bosses on floors 5, 10, and 15. Executive summon slots are occupied by inert test bodies in that comparison to isolate boss timing from the intentionally changed melee minions.

All 1,658 prior focused assertions passed, for 1,812 total. Changed JavaScript syntax checks passed. No full playthroughs were needed for this change.

Browser checked the same encounter twice using arrow keys and Guard:

- Step into the gap: 39 → 29 HP immediately on turn 1, one logged 10-damage hit, and no ready warning.
- Guard: enemy closes while health stays 39/39 on turn 1. Continued guarding preserves its windup; eventual strike on turn 3 deals 6 instead of 10.

No app console errors. Evidence: `output/final-cut/v015-approach-hit.png` and `v015-guard-approach.png`.

Production originals backed up at `/home1/anrvxfmy/deploy-backups/final-cut-v015-20261031/`; live hashes checked before backup and installation. Production route, seven versioned assets, and guest-private save/testing boundaries are recorded in `output/final-cut/v015-live-verification.json`. No commit/push.

The 0.14 scripted win rates predate this deliberate combat change and were not remeasured.
