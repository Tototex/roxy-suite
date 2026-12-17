# Final Cut 0.11 — boss timing and closing strikes

Published October 30, 2026. Only `app.js` and `engine.js` changed on production.

Boss death effects finish before level-up, loot, or end-screen prompts appear. The delay uses the actual effect deadline, including the cast lead-in. Paid actions are blocked during that interval, and queued movement is cancelled. Saves and rewards still happen immediately; the animation is transient. The timer checks the current run and screen before opening a deferred prompt.

Reel Runners now spend their two actions on either two movement steps or one movement step plus one immediate melee strike. Moving twice cannot also deal damage. Existing stationary windups and the Duelist's two-hit telegraph remain. Guard mitigates the closing strike, stun cancels the whole turn, and blocked paths remain impassable. Runner target tips and help explain the immediate closing attack.

Validation: 1,125 focused checks passed across tempo/death/score (161, including fixture validation), inventory (58), keyboard input (14), reinforcement/warp (288), synergies (118), commerce/effects (470), and 0.10 quality (16). Both changed JavaScript files passed syntax checks. No full playthroughs were performed.

Browser fixtures verified bosses on floors 5, 10, and 15: no modal immediately after a lethal hit that grants a level; the level-up dialog appears afterward. A movement input during the floor-10 finale left the turn counter at 1. No browser console errors. Screenshots: `output/final-cut/v011-boss-before-level.png` and `v011-executive-before-level.png`.

Production originals backed up to `/home1/anrvxfmy/deploy-backups/final-cut-v011-20261030/`. Guarded hashes checked before backup and installation. Live verification is recorded in `output/final-cut/v011-live-verification.json`.
