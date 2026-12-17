# Final Cut 0.2.1 balance and playtest notes

The current build changes new takes to rules 2. Existing takes retain their original balance, recovery and equipment rules; starting a new take is required to try the new balance. Save format and account ownership are unchanged.

## What changed

- Six compact rooms per floor reduce empty walking. Click/tap explored floor to walk; movement stops when a foe appears, a choice opens, or the player intervenes. Hidden routes are never used.
- Waiting becomes Guard: 45% less incoming damage for that turn, without free focus regeneration. Focus now comes from kills, scene changes, green rooms, levels and specific equipment effects.
- Recovery, armor and growth no longer erase most incoming damage. Armor has diminishing returns, vitality supplies health rather than more armor, and the field kit has limited stock each scene.
- Matinee offers extra health, reduced incoming damage and more recovery. Midnight is standard. Premiere adds a harder option with fewer starting supplies.
- Enemy roles create different positioning problems: long ghoul swings, wider paparazzi flashes, armored sentinels and armor-exposing slime hits.
- All five classes have an additional passive. Fifteen equipment effects support shielded melee, alternating spells, movement before shooting, stun attacks, healing on kills, focus recovery and defensive casting. Comparisons explain the effects before equipment is replaced or salvaged.
- Gold exit stairs, an EXIT label and a matching minimap marker distinguish stairs from green rooms. Enemy attack and armor are visible when targeting.

## Boss fairness fixes

Boss rooms on scenes 5, 10 and 15 start with the boss alone rather than an extra ordinary mob pack. Boss health in standard mode is the original 77 / 102 / 127, rather than using health inflation as the principal difficulty change.

Large boss attacks display a two-turn countdown. A player at the center of the 3-by-3 warning can make both moves needed to escape. Boss stuns are brief, preventing indefinite control. The Executive can have at most two living understudies; these have reduced health and attack, and grant no farmable rewards.

## Playtest evidence

Luna played the original opening in the browser. Basic bump attacks were forgiving, focus and recovery stayed plentiful, and navigation occupied much of the opening. It also identified confusing exit/green-room art. The parent agent played a complete opening floor of the new build, using the Stunt Double's shield/primed strike and equipment comparisons. Click walking was tested over a long explored route and stopped on revealing an enemy.

The parent also tested the scene 10 and 15 large warnings in the browser: both counted 2 → 1, both allowed two escape moves, and both attacks missed without health loss. Phone-size gameplay, movement buttons, spellbook and kit dialogs were checked at 390 × 844. No browser errors were captured during these checks.

A checkpoint from a legally replayed Illusionist run was imported through the normal save UI at scene 15, turn 861. The parent manually completed the remaining boss fight and exited with 34 health. The checkpoint had earned equipment, only 1 focus and no tonics; dodging the takeover and choosing melee trades still allowed victory. The earlier floors in that run were simulated, not manually played.

### Five standard-mode completion witnesses

These runs begin with `create`, use legal actions and actual equipment drops, defeat all three bosses, and reach the final victory. Each recorded action is independently replayed and its resulting save validated. These are selected successful seeds, proving viability rather than measuring player win rates.

| Class | Seed | Turns | Final health | Final equipment |
| --- | --- | --- | --- | --- |
| Stunt Double | 916 | 1,030 | 44 | Breakaway Maul / Mirror Cape / Golden Ticket |
| Illusionist | 921 | 876 | 34 | Arc-light Staff / Crash-pad Vest / Moonstone Reel |
| Noir Detective | 912 | 820 | 61 | Ricochet Revolver / Noir Trench Coat / Rhythm Reel |
| Scream Queen | 924 | 1,196 | 69 | Echo Microphone / Quick-change Jacket / Director's Signet |
| Director | 918 | 998 | 40 | Echo Microphone / Quick-change Jacket / Rhythm Reel |

The fog-limited test player uses only explored routes, visible foes/props and remembered observations when planning. In the 20-run sample using seeds 901–904 across all five classes, basic attack mashing won 0 runs, reached scene 8 in 3 runs and had a median final scene of 7. The tactical policy won 5, reached scene 8 in 18 and had a median final scene of 12; one tactical attempt hit the controller's decision limit.

A wider tactical survey of 25 seeds per class produced 8 Stunt, 3 Illusionist, 2 Noir, 1 Scream and 7 Director wins. Several runs hit controller limits, particularly Scream. These are controller outcomes, not human win rates, and do not establish equal class difficulty. Scream and Noir deserve further human balance feedback. Controller-limited results are inconclusive, not asserted game softlocks.

## Verification

- `tests/final-cut/engine.cjs`: 4,697 checks, including 750 generated floors and 30 legal simulations. The older simulation policy is intentionally simple and is not the class-viability benchmark.
- `tests/final-cut/synergies.cjs`: 119 checks for all 15 equipment effects, five passives, legacy rules, malicious equipment slots/effects, resource rules, stacked pickups, known-route walking, boss stun limits, all three two-step escapes and boss room isolation across 60 seeds.
- `tests/final-cut/class-runs.cjs`: five standard victories, 15 bosses and 5,226 independently replayed legal actions.
- `tests/final-cut/wordpress.php`: 31 checks on real WordPress/database storage, including private account isolation, nonce/guest rejection, exact roundtrip, revision conflicts, concurrent locks, size/schema rejection, rules-2 and classic saves. Only isolated reserved fixture metadata is written and cleaned up.
- JavaScript syntax checks and live PHP lint pass. Served files, cache version URLs, save authentication, live game and original arcade endpoint are verified after deployment.

The browser checks cover a desktop Chromium environment and a phone-size viewport. Physical phones, Safari and a broad human difficulty study remain outside this pass.

## Release and recovery

Production: <https://newportroxy.com/roxy-arcade/?roxy_game=final-cut>

The 0.2 release backups are under `/home1/anrvxfmy/deploy-backups/final-cut-v02-20261028/`. The final 0.2.1 engine/app update is backed up separately under `/home1/anrvxfmy/deploy-backups/final-cut-v021-20261028/`. Deployment checks the previous live hashes before changing files and retains originals for targeted rollback. No Git commit or push is included.
