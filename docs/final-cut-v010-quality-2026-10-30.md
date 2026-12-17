# Final Cut 0.10

Live: https://newportroxy.com/roxy-arcade/?roxy_game=final-cut

Minimap marks explored items in green, explored concessions in purple, visible enemies in red/pink, stairs in their existing colors and the hero in gold. Hidden enemies are not disclosed; consumed objects disappear. The minimap includes a small foe/item legend.

Reinforcement arrivals retain their schedule but emit no warning effect, notice or footsteps log. A newly visible enemy produces a small status message and stops queued click-to-walk or held-key travel. Enemies already in view do not block a fresh movement command. Input checks the held direction again after a step, so a sighting interruption cannot schedule another step accidentally.

Loot offers gold primary Equip on the left, then Pick Up and Inventory. Concession inventory entries sell immediately on click or Enter, with no confirmation. Supplies remain available repeatedly, including stands whose older saves marked those supplies sold; equipment alone is one per stand. Gold, safety, paid-turn and full-resource restrictions remain in force.

Natural recovery grants one health every eighth paid turn and one focus every sixth paid turn, including guard and stair turns. Menus, free actions, failed moves and real-world waiting do not recover resources. Recovery is bounded by maxima and never revives an ended take. Rates are visible beside the hero and successful recovery is recorded in the log without a popup.

964 focused checks passed: 16 new quality checks, 58 inventory, 14 input, 288 spawn/warp, 118 arena synergy and 470 commerce/render checks. Former no-regeneration expectations were updated for the requested behavior. No full playthroughs or balance matrices were run. Browser fixtures verified a one-second hold stopping on its first newly visible enemy at turn 1, minimap enemy/item markers, primary Equip ordering/focus, and one Enter selling a spare for 14 gold without a second dialog. No application console errors observed.

Only engine.js, input.js and app.js were deployed. Original live hashes matched the 0.9 baseline, with backups at `/home1/anrvxfmy/deploy-backups/final-cut-v010-20261030/`. All seven versioned served assets match local bytes; page returns 200; guest save/testing endpoints return 401. Live existing classic Noir take remains at turn 2 after inspection, with the new recovery explanation. PHP/save schema unchanged. Manifest and verification: `output/final-cut/v010-manifest.json`, `v010-live-verification.json`. No commit/push.
