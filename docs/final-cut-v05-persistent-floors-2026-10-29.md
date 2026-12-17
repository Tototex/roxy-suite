# Final Cut 0.5: persistent floors and balance

Released to https://newportroxy.com/roxy-arcade/?roxy_game=final-cut on 2026-10-29.

## Functionality

New takes use rules4. Blue stairs at each entrance after floor1 return to the previous floor; gold stairs go down. E, the stair button, or tapping the hero while on stairs uses the correct direction. Existing takes keep their rules; their earlier floors were never saved and cannot be reconstructed. The lobby explains that persistent floors require a new take.

Stored rooms preserve maps, exploration, living enemy health/positions/intents, loot, concession stock, and once-per-floor equipment charges. Inactive floors pause. Stair use spends a turn in the departing room, so a marked attack still resolves. Only a first visit to a new deepest floor grants scene recovery. Revisits never reset enemies, supplies, rewards or stock. Cached stairs do not regenerate a room or rewind RNG. Remaining concessions can be bought after returning with more gold.

Scene counters include revisits and stair travel. Each clear bonus is awarded once, pace can decrease during backtracking, and completion records retain the deepest reached floor even if a run ends upstairs. Device/account saves and export/import include all rooms. Bounded nested validation rejects missing rooms, duplicate caches, malformed state, counter inflation and invalid stairs.

Scream's controlled melee grants3 focus on Matinee/Midnight, with the previous2 on Premiere. Health reward remains1, damage bonus remains4, and bosses still allow only one stunned follow-up. UI coaching explains closing to melee before screaming at a boss. Premiere's enemy-health multiplier decreases from1.08 to1.06 for new takes; other combat rules remain. No player health boost or longer boss stun was added.

## Balance evidence

The tester incorrectly used the static five-focus Scream cost instead of the actual four-focus cost. It also missed Noir's post-step discount, wasted focus on guaranteed melee finishes, failed to prioritize some stunned adjacent follow-ups, and could oscillate when a target left sight. These policy issues were corrected using visible or remembered explored information, before interpreting class results.

Final engine SHA256:30bac079111072faaa57a4d5eb90c0315b4679e21519ac4d6475bf351bd660a8.
Final policy SHA256:3a50470bb11ceebecc0e3425519180d7f7b20e3fe7904a91c9767a7b15565ecc.

Calibration7101-7130 plus disjoint holdout7201-7230:900 forward attempts,300 per mode,60 per class/mode. Overall258/300 Matinee (86%),147/300 Midnight (49%),66/300 Premiere (22%), zero stalls. These are tactical-controller outcomes, not measured human win rates or proof of exact per-class80/50/20 balance.

| Class | Easy wins/60 | Medium wins/60 | Hard wins/60 |
| --- | ---: | ---: | ---: |
| Stunt Double |56|28|11|
| Illusionist |51|31|9|
| Noir Detective |53|32|15|
| Scream Queen |51|25|17|
| Director |47|31|14|

Class variance remains: Stunt is especially forgiving on easy; Scream medium and Illusion hard remain below target. Aggregate targets are close. Stronger variants were rejected: cheaper Scream casts, longer boss stuns and removing the full hard health bonus made runs too forgiving.

The separate200-attempt remembered-shop backtracking study had zero stalls;131 runs bought on retreat. Travel can help supplies but costs turns and can expose the hero to attacks, so returning is situational. It is not mixed into the900 forward-run benchmark. Reports are under output/final-cut/matrix-rules4-final-combined.json, backtrack-study-7101.json and related ablations.

Fifteen selected class/difficulty witnesses independently replay15,876 legal actions, win all15 scenes and defeat45 bosses. These demonstrate viable completions, not win-rate sampling.

## Functional verification

5,700 local named checks passed:4,697 engine,118 older synergies,731 rules3,130 persistent-floor/current balance contracts,14 input,10 music. Real WordPress:31 private-save,39 rules3/scoreboard and30 persistent-save/board checks, totaling100. Overall5,800 named checks plus balance attempts and legal replays. QA uses nonexistent reserved account IDs and isolated board options, with cleanup; no public score was posted.

Browser checks covered blue/gold stairs, returning to concessions with sold stock retained, buying remaining stock, saving/reloading persistent floors, keyboard and button stair use, and390x844 layout. Scream's earned scene10 checkpoint was played through a marked-attack dodge, Rhythm Reel recovery, stun and melee finish; then10→9→10 retained health/focus and the defeated boss. From an earned full-health final-boss checkpoint, the parent completed the entire127-HP boss fight and final exit at73HP,1153 turns and34,426 points. Earlier floors in these checkpoints were legally simulated, not manually played. The browser-exported victory validates and roundtrips through actual WordPress with an identical derived score. A new target-hint ReferenceError found during browser QA was fixed before deployment.

Long-run account testing found a pre-existing Unicode persistence bug: the database connection replaced a minus character inside serialized PHP strings, invalidating serialized lengths. New writes store escaped JSON inside a revision envelope and reread it before reporting success. Existing readable array saves are supported. This fixes new writes; no user rows were scanned or rewritten. Both full-engine and browser-exported15-floor saves now roundtrip exactly. Payload allowance rises to512KB for stored rooms; actual final test saves are around70KB compact JSON.

## Release

Only final-cut.php,art.js,engine.js,app.js deployed. Live old hashes were checked before overwrite and originals retained under /home1/anrvxfmy/deploy-backups/final-cut-v05-20261029/. All seven served asset bytes match local files with filemtime versions. Live0.5 loads without console warnings/errors; game and public boards return200, guest private save correctly returns401. Existing device take was preserved. No Git commit/push. User requested stopping further playthrough tests after these results; only release verification and cleanup followed.

Physical phones and Safari are outside this pass; phone-sized browser layout was checked. Native app packaging remains future work.
