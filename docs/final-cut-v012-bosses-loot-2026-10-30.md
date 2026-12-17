# Final Cut 0.12 — loot exits and boss attack patterns

Published October 30, 2026. Production changes: engine.js, app.js, art.js only. Existing saves retain their format; classic rules keep their prior boss behavior.

## Loot

The find dialog offers Equip (gold primary), Pick Up, Inventory, and Leave it. Escape explicitly leaves the find instead of merely hiding its pending choice. Finds remain on their tile for E retrieval. Opening Inventory during a pending find always preserves the loot navigation context; Escape there returns to the find.

A full bag disables Pick Up, but Equip now puts the replaced item on the floor, retaining all twelve spares. The dialog explains this. Object-cap failures retain both the pending find and current gear. No inventory data is deleted to make space.

## Bosses

Current rules bosses cycle three patterns with two paid actions of warning, followed by a recovery turn. No HP or attack-stat inflation was introduced.

- Censor: cross centered on the player's marked position, seven-tile directional beam, and a ring at Manhattan distances 2–3 from the boss. The ring leaves a safe inner pocket and outer perimeter.
- Practical Horror: targeted smash, toxic lane/cross, and a close-range howl. Toxic ground persists for two additional paid turns, deals 40% base attack before armor/guard, and uses green skull tiles with explicit instructions. The boss holds still during the hazard. Stun interrupts the pattern; killing the boss removes its ground hazard. No real-time timer punishes reading menus.
- Executive Producer: targeted takeover, a three-wide seven-tile contract sweep, and an adjacent area attack paired with summoning up to two weaker understudies. Summons cannot act in their creation turn.

Boss sprites are 48px compared with ordinary 32px sprites. Six new original pixel effects distinguish the additional attacks; existing three major boss effects remain. Target tips explain escape strategies and recovery openings. Cosmetic effects do not enter saves or change combat timing. The 0.11 death-animation delay remains.

## Validation

1,474 focused JavaScript checks passed: bosses/loot 345, inventory 57, tempo/death/score 154, keyboard 14, spawns/warp 288, synergies 118, commerce/effects 482, recovery quality 16. Effect checks cover all 35 distinct geometries and reduced-motion drawing. No full playthroughs or win-rate measurement.

All five classes were checked against all three attacks from all three bosses in bounded arenas. Every pattern has an escape within its warning window; marked tiles actually deal damage; poison expires; stuns cancel windups; state roundtrips validate. Production PHP accepted 18 read-only synthetic save cases covering windups, hazards, and recovery without touching any player account.

Browser checks confirmed full-bag primary Equip, disabled Pick Up, Leave it, Escape followed by successful movement, retrieving and equipping with a full bag, poison instructions/lifetime, and dodging the Executive's wide sweep without health loss. No app console errors.

Evidence: `output/final-cut/v012-full-inventory.png`, `v012-executive-sweep.png`, and `v012-live-verification.json`. Production originals: `/home1/anrvxfmy/deploy-backups/final-cut-v012-20261030/`. Live hashes were guarded before backup and installation.
