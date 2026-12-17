# Final Cut 0.4: keyboard menus and Q spell selection

The full casting and game-menu flow supports arrows and Enter. Casting arrows select a class, Enter moves to difficulty, then to Roll camera. Native selects retain native arrow behavior. Escape or M opens a game menu with Resume, Spellbook, Concessions, Records, Save, Help, Music, Sound and Lobby. All dialogs include visible focus and navigation hints; disabled controls are skipped. Record tables support native keyboard scrolling and Enter to move onward. Required equipment/talent choices cannot be dismissed by Escape.

Tap Q casts the selected ability on release. Holding Q for 350ms opens a picker with the class ability and learned spells. Selecting is free and never casts; the Q assignment persists through device/account saves and backups. Old saves without a Q assignment default to their class ability. Blur, backgrounding, pointer input, other gameplay input and modal opening cancel pending Q input. OS key repeat cannot cast extra times. Targeted casts use the selected visible target; Tab and Shift+Tab cycle targets.

Field purchases are rejected under every saved rules version. Concessions is gray off the counter; both its button and the game menu become available on the stand. Buying still requires safety, gold and unsold stock. The tonic pack now grants two tonics for 40 + floor gold; it remains one purchase per stand. Tests found the previous one-tonic recovery too tight after field-kit removal, so the pack replaces a small portion of that lost recovery without adding remote purchases.

## Verification

- 4,697 engine, 118 equipment/synergy, 731 current-rules, 14 input and 10 music checks passed: 5,570 local checks.
- Actual WordPress candidate integration: 31 private-save and 39 current-rules/scoreboard checks passed, including selected-spell roundtrip, missing-field compatibility and malformed Q slot rejection. Reserved QA metadata and isolated board option are cleaned.
- Fifteen selected completion witnesses (all five classes on all three difficulties) independently replay 15,454 legal actions and defeat 45 bosses. These demonstrate viable wins, not win-rate estimates.
- The unselected 150-run tactical-controller sample (seeds 3201-3210 per class/difficulty) has 80% Matinee, 44% Midnight and 18% Premiere wins, with no stalls. See output/final-cut/matrix-v03-3201.json. Controller outcomes are not measured human rates. The same seeds with only one shop tonic gave 80%, 44%, 14%.
- Scream remains below the requested per-class target: the broader controller survey found 32/100 Midnight and 13/100 Premiere wins. It is playable and has winning witnesses, but this release does not claim class balance is finished. No class damage/health changes were bundled into this controls update.
- Browser checks used only UI keyboard input for casting, native difficulty selection, new-run confirmation, menu navigation, records/community loading, save import/confirmation, chained loot/talents, assigning Q, casting Mend once (one turn, five focus, twelve health), persistence after reload, purchasing a floor-14 tonic pack and soda, skipping sold stock, and disabling Concessions after stepping away. Holding Q opened the picker at turn zero without casting on release. Fixed a chained-choice focus issue found during testing.
- Manually completed Scream Queen's earned Scene-15 checkpoint with the new keyboard controls. Earlier floors were legally simulated, not manually played. Holding Q was free, tapping Final Girl stunned the boss, an adjacent follow-up triggered Echo Microphone / Director's Signet / Final Blow (+2 focus, +1 health), boss loot was salvaged with arrows/Enter, and the final exit completed at 916 turns / 34,122 points / 73 HP. This was a checkpoint playtest, not another full-run balance attempt.
- Spell picker and game menu visually checked at desktop and 390x844; no console warnings/errors in preview. Physical mobile devices and Safari were not tested.

## Release

Only app.js, engine.js, input.js, style.css and final-cut.php change in production. Pre-change production hashes match the local 0.3.1 baseline. Originals and tested candidate are preserved under /home1/anrvxfmy/deploy-backups/final-cut-v04-20261029/. Dependencies and save validation are installed before the new app. Asset content and filemtime versions are verified after installation. No commit or push.

Live verification confirms PROTOTYPE 0.4, working hold-Q and arrow-menu focus, disabled off-counter Concessions, unchanged existing take turn count, and zero browser warnings/errors. All seven served assets match local bytes and include filemtime versions. Game and both public boards return 200; guest private save correctly returns 401. Total named local + WordPress checks: 5,640.
