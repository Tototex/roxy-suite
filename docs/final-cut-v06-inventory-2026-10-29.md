# Final Cut 0.6: spare-equipment inventory

Live: https://newportroxy.com/roxy-arcade/?roxy_game=final-cut

The prop case holds12 spare pieces, alongside the three equipped slots. Open with I, the Inventory button, or the game menu. Arrows move focus and Enter opens/confirms. Each spare shows its slot, rarity, power and effect; its detail compares it with the currently equipped piece.

Loot now offers Store, Equip (keep previous gear), Salvage, and Manage inventory. Equipping a find stows the outgoing piece instead of deleting it. Inventory swaps exchange a spare with the worn item in place, so they work with a full bag. If a new find cannot fit, Store/Equip are disabled and Manage is focused. The pending find is retained while the player salvages a spare and returns to the choice; Escape also returns to the waiting find. Nothing is silently discarded.

Inventory swaps spend one turn and require safety from nearby alerted foes. They count toward scene pace and preserve once-per-floor equipment charges. Spare items have no active stat/passive effects. Spare salvage is free when safe and consumes the item exactly once, using the existing gold/Golden Ticket effects. During a pending loot choice, salvage is allowed to free space; equipping spares is blocked until that choice is resolved. Salvaging a spare requires a separate confirmation. Finished takes support inspection only.

The optional inventory array works with existing saves; missing inventory means an empty case. Spares persist in device/account saves, backups and between stored floors. The existing escaped-JSON account envelope is retained. JS/PHP validation checks12-slot capacity, item shape, matching slot/effect and valid powers, and the new gear action marker.

## Focused verification only

No full playthroughs or balance matrices were run, as requested.59 inventory contract checks and14 input checks passed. They cover storing/equipping, retaining the old piece, inert spare effects, one-turn swaps, full-bag recovery, safe-action checks, finite salvage/Golden Ticket rewards, invalid indices/state, charge preservation, old-save compatibility, concession equipment and floor travel.18 actual WordPress checks passed, including full/partial inventory, Unicode/quote roundtrips, pending finds, malformed state and restoration of a save without inventory. The reserved QA account metadata was cleaned; no real user or public score data was changed.

Browser checks used normal save import and keyboard input: store a find, compare/equip a spare, retain outgoing gear, reload, manage12/12 spares, confirm salvage, return to the pending find and store it. Phone-width comparison fits390x844 without horizontal overflow. Live0.6 opens an empty inventory on an existing classic take without changing its turn/health/focus/gold; no console errors. The full-run test controllers were taught to free an inventory slot for a pending find, but were not run. Prior balance estimates predate this inventory feature and were not remeasured.

Only final-cut.php,style.css,engine.js,app.js were deployed. Original live hashes matched the0.5 baseline and backups are retained at /home1/anrvxfmy/deploy-backups/final-cut-v06-20261029/. All seven served assets match local bytes with filemtime versions; game returns200 and guest private save correctly returns401. No commit/push. Physical mobile devices and Safari were not tested.
