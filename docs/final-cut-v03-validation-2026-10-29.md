# Final Cut 0.3 — balance, encounters, music and records

Production: <https://newportroxy.com/roxy-arcade/?roxy_game=final-cut>

New takes use rules 3. Rules 1 and 2 saves retain their original combat, recovery and equipment rules. Music, keyboard travel and the record book also work around older takes, but new encounters and scored runs require starting a new take. The lobby explains this. Save version 1 and the existing private account-save endpoint remain compatible.

## Class diagnosis and changes

The initial Scream/Noir investigation found both class weaknesses and test-player errors. The controller could choose a visible enemy without a known route and stall despite reachable unexplored tiles. It also spent Scream's stun window approaching distant targets and often skipped Noir's movement bonus. Those planning defects were fixed before using the matrix for balance decisions; controller stalls are never counted as wins.

- **Scream Queen:** Final Girl costs 4 focus and gives ordinary enemies two follow-up moves after the casting turn. Melee against a stunned enemy adds 4 damage, restores 2 focus and restores 1 health, once per action. Casting nearby, closing a tile if necessary, and landing the follow-up is the intended loop. Echo Microphone and Rhythm Reel strengthen it. Boss stuns remain short, so repeated boss control still consumes focus.
- **Noir Detective:** moving before Deadeye adds 4 damage, reduces its focus cost from 4 to 3 and bypasses enemy armor. Repeated stationary shots lose these benefits. Rhythm Reel supports hybrid melee/shooting; Ricochet Revolver adds value against groups.
- **Stunt Double:** new takes get 6 shield and a 3-damage primed melee bonus, down from 8 and 4. This keeps the durable role while reducing its advantage over the other classes.
- **Illusionist:** alternating Practical Magic and learned spells adds 5 damage. A learned spell immediately after Practical Magic costs 1 less focus. Repeated casts lose the alternation benefits.
- **Director:** ordinary enemies allow three follow-up moves after the casting turn; damaging a stunned enemy returns 2 focus once per action. Boss control is still capped.

Difficulty tuning changes resource budgets as well as enemy stats. Matinee has extra starting health, reduced incoming damage and additional recovery, but no longer supplies an extra focus on every kill or a second field-kit purchase each scene. Premiere uses a restrained enemy increase and two starting tonics. Standard boss health remains 77 / 102 / 127.

## New systems

**Music:** an original eight-bar chip-noir composition synthesized with Web Audio, with melody, bass and light percussion. No recordings or samples are downloaded. Music has its own persistent on/off control, independent of sound effects. It starts after interaction, silences in the background and stops scheduled voices when switched off. Browser tests caught and fixed a timer binding error that the audio mock alone did not expose.

**Held keyboard travel:** arrows and WASD move immediately, repeat after a short hold, then advance every 125 ms. Repetition stops on a visible foe, choice, wall, release, hidden page or focus loss. Combat uses deliberate single presses. A browser hold test advanced six tiles and stopped on revealing a foe. This avoids depending on the operating system's repeat setting.

**Rare monsters:** from scene 3 onward, a floor has a 22% chance to replace one ordinary enemy with a special encounter. There is at most one per floor, with no added health pool. The Cursed Projectionist marks a beam area and can retreat; the Silver-screen Slasher marks a rush lane and commits to it. Both expose a two-turn warning and two recovery turns. They have original pixel sprites and purple frames, and the target panel explains counterplay. Cover blocks the beam. Rare enemies no longer accidentally inherit ghoul reach, paparazzi spread or slime acid from their underlying spawn. Visible warning tiles remain visible even when their source moves out of sight.

**Concessions:** stands appear before bosses on scenes 4, 9 and 14, plus occasional other nonboss floors. They sell one tonic, soda, popcorn combo and visible equipment prop each. Purchases use earned gold and spend one turn; alerted nearby foes prevent shopping. Stock persists through save/reload. Gear enters the normal comparison/equip/salvage flow.

**Records and scores:** per class and difficulty, track furthest scene reached, scenes cleared, completed takes, wins, best score and fastest win in turns. Keep ten personal scores per difficulty. Completion shows each scene's turns, kills and pace bonus.

Points = 100 × kills + 750 × bosses + 400 × scenes cleared + Σ[8 × max(0, 180 − scene turns)] + 5,000 for victory. Summoned enemies give no score, XP, gold or drops. Time means player turns, never real seconds; pausing does not penalize a run.

The community board is separate by difficulty. Posting is optional and names the account's public Roxy display name; personal saves remain private. Only an account's persisted, finished rules-3 take can be posted. The server derives points rather than accepting a submitted score number, bounds the record, keeps one best per account/class/difficulty and returns only public summary fields. This is a casual browser-game board, not server-authoritative anti-cheat or the arcade's prize leaderboard.

## Final balance sample

Three fixed seed blocks, 3201–3210, 4201–4210 and 5201–5210, cover **450 complete attempts: 30 per class per difficulty**, with **zero controller stalls**. The third block was added after the initial class calibration. The final reports include all wins and losses and bind to engine SHA-256 `b17a9102b9ed43b01f152cbbdf4494f6805d30559378fec3e15714dbd06e0a69`.

| Difficulty | Target | Final wins | Rate |
| --- | --- | --- | --- |
| Matinee / easy | 80% | 126 / 150 | 84.0% |
| Midnight / medium | 50% | 71 / 150 | 47.3% |
| Premiere / hard | 20% | 35 / 150 | 23.3% |

| Class | Easy wins / 30 | Medium wins / 30 | Hard wins / 30 |
| --- | --- | --- | --- |
| Stunt Double | 29 | 13 | 4 |
| Illusionist | 24 | 15 | 6 |
| Noir Detective | 28 | 17 | 8 |
| Scream Queen | 24 | 12 | 7 |
| Director | 21 | 14 | 10 |

These are explored-map tactical-controller outcomes, not measured human win rates. The controller observes visible foes and remembered/explored routes, chooses gear/talents, uses supplies and shops, and responds to attack warnings. Different strategies and experience will change the rates. Class-level samples remain small, and the per-class spread above is intentionally reported rather than hidden by the aggregate.

Fifteen selected winning witnesses—every class on every difficulty—were independently replayed with public legal actions and a validated save after every action. Together they contain **15,557 actions and 45 boss defeats**. They prove viability; the unselected 450-run matrix is the balance sample.

## Hands-on checks and fixes

The parent played Scream's opening combo and verified two stunned melee follow-ups, focus recovery and the Vampire Prop Blade finish. It also defeated the Projectionist and Slasher without damage by using the warnings, recovery windows and Noir's aimed shots. These rare-enemy/store review states use deliberate QA setup, not claimed full playthroughs.

Noir's earned scene-10 checkpoint was completed manually, including corridor dodges and the two-step boss escape. The earned scene-15 checkpoint was completed using Rhythm Reel melee recovery, a movement-discounted Deadeye, a tonic and a takeover dodge. The final take ended at 954 turns, 75 kills, 71 health and **34,718 points**. Earlier floors in those checkpoints were legally simulated, not manually played.

Luna defeated the scene-10 boss with Scream, visibly triggering Mirror Cape, Echo Microphone, Rhythm Reel and Final Blow. Luna's scene-15 attempt lost after a missed stun follow-up and boss/understudy hits. That loss was retained as player feedback, not discarded or treated as a reason to guarantee victory. The full legal winning replays still include Scream on all three difficulties.

Other browser checks covered music on/off and preference restoration, held travel stopping at a revealed foe, stock and gold changes, equipment purchases, export/import, class completion and score records, account posting against the isolated preview service, correct difficulty after posting, and layout at 390 × 844. A phone header wrapping issue, record-dialog width, empty-board copy and the wrong-difficulty posting view were fixed. Final fresh preview loads had no console errors.

## Automated and server verification

- Engine: **4,697 checks**, including 750 generated floors and 30 older-policy legal simulations. This simpler controller is not the balance benchmark.
- Earlier equipment/rules-2 contracts: **119 checks**.
- Rules 3: **714 checks**, including Scream/Noir/caster combos, shop transactions/stock, score pace, no summon farming, rare-enemy dodges/recovery/cover and 200 late-floor generations.
- Music: **10 checks** for composition, opt-in, voice scheduling, background silence and immediate off.
- Held input: **8 checks** for delay, repeat, release, threat stops, OS-repeat deduplication and wall/focus stops.
- Real WordPress/database: **31 save checks + 33 rules-3/scoreboard checks**. These cover exact new metadata roundtrip, score derivation matching the exported browser victory, malformed state, authentication/nonces, private account isolation, revision conflict, independent database locking, public-field filtering, best-score replacement, difficulty separation and cleanup.
- JavaScript syntax and PHP lint pass. The final selected victory replays and complete 450-run matrix pass against the same engine source.

That is **5,612 named checks**, in addition to the completion replays and balance attempts. Backend tests use reserved nonexistent account IDs and a separate QA board option; they clean their metadata and never populate the public board or alter prizes/subscriptions.

Run local checks with Node. `prepare-backend.cjs` creates reproducible server fixtures and preserves an existing exported winning take. `balance-matrix.cjs <seedStart> <count>` writes exact reports under `output/final-cut/`. Browser UI review fixtures are explicitly separate from completion witnesses.

Physical phones, Safari and a broader human play study remain untested in this pass. The web code stays independent of native app services for a future mobile wrapper.

## Forum review

These are qualitative player preferences, not universal requirements:

- Players in the [roguelikes auto-explore discussion](https://www.reddit.com/r/roguelikes/comments/1qultaa/roguelikes_with_autoexplore/) describe repetitive travel as tiring and appreciate held movement that stops at enemies. Applied: safe held travel, while retaining compact floors and deliberate combat.
- The [Dungeonmans auto-explore thread](https://steamcommunity.com/app/288120/discussions/0/365172547942881373/) distinguishes navigation convenience from automating combat. Applied: travel stops on threats and choices; it does not attack or choose equipment automatically.
- Players discussing [late Pixel Dungeon ranged enemies](https://www.reddit.com/r/PixelDungeon/comments/1gfmun6/) recommend pillars, corners and breaking sight, while also describing frustration with ranged pressure. Applied: marked attacks, meaningful recovery, cover, a limit on rare encounters and visible counterplay hints. Avoided: unavoidable ranged damage and endless retreating enemies.

Deferred: hunger, durability, inventory busywork, power locked behind repeated wins, and real-time speed scoring. These would add friction or undermine the turn-based/mobile-friendly experience without solving the current game’s needs.

## Release and recovery

Only the Final Cut game files are deployed. Previous production files and the tested candidate are retained under `/home1/anrvxfmy/deploy-backups/final-cut-v03-20261028/`. Live hashes are checked before overwrite, originals are compared with the backup, dependencies are installed before the new app, and served asset/version equality and the affected routes are verified afterward. No Git commit or push is included.
