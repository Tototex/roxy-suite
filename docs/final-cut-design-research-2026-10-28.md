# Final Cut: The Midnight Lot

Playable proof of concept, researched and built October 28, 2026 for the Newport Roxy arcade.

## The pitch

The Roxy's midnight screening has trapped its final reel inside a cursed studio lot. Five members of the cast and crew descend through fifteen procedurally generated movie sets. Each floor is a scene; every fifth floor has a boss. Recover the final reel and bring the theater's lights back on.

A turn-based, top-down dungeon crawler is the strongest initial fit for the website and a possible mobile app. It borrows the exploration/build appeal of the requested references, without copying their code, art, maps, characters, or interfaces. It deliberately does not attempt Barony's real-time first-person multiplayer scope in a browser proof of concept.

## Player research

These are qualitative observations from a small, intentionally selected sample of Reddit and Steam forum conversations, including disagreement. They are design leads, not a representative survey or proof of market demand. Historical threads help identify persistent problems; current threads help check whether those problems still arise.

| Source | What players liked or disliked | Design response |
| --- | --- | --- |
| [ShatteredPD: I love this game, February 2026](https://www.reddit.com/r/ShatteredPD/comments/1qtipvh/i_love_this_game/) | Players praise replayability, equipment-driven creativity, learning through readable systems, and a free experience without ad-based resurrection. | Five classes available immediately, randomized floors and drops, clear stats, no purchases or ad revives. |
| [PixelDungeon: favorite class discussion, April 2023](https://www.reddit.com/r/PixelDungeon/comments/12n3asz/) | Different players favor different classes; comments describe particular drops becoming more interesting through class interactions. Some find a class hard while others win with it first. | Distinct starting skills/spells, equipment useful across classes, explicit class descriptions, forgiving mode rather than a mandatory class grind. More item synergies are a next milestone. |
| [PixelDungeon: six-challenge build discussion, September 2026](https://www.reddit.com/r/PixelDungeon/comments/1w5jii0/what_are_your_must_haves_to_beat_6_challenge/) | Experienced players describe adapting to what drops rather than needing one prescribed item; movement, defense and range enable many solutions. | Power, vitality and arcana talent choices; melee, ranged, healing and control spells; gear comparisons and salvage choices. |
| [PixelDungeon: New player, November 2024](https://www.reddit.com/r/PixelDungeon/comments/1gq0430/new_player/) | An overwhelmed new player reports food pressure, swarms and unidentified equipment. Replies emphasize system knowledge and experimentation. | Guaranteed starting supplies, identified gear, visible enemy windups, small contextual messages, no hunger or durability. |
| [Barony: New player frustrations, February 2021](https://www.reddit.com/r/baronygame/comments/lrxv1r/new_player_frustrations/) | Appraisal, comparing gear, hunger pressure and off-class skill grinding cause friction. Replies explain that these are intertwined systems and some classes are deliberately harder. | Instant comparisons, three equipment slots, finite enemies, general XP, no appraisal chores. All five prototype classes support solo play. |
| [Barony: loot management is exhausting, August 2026](https://www.reddit.com/r/baronygame/comments/1vky0ln/as_a_new_player_loot_management_is_exhausting_any/) | A new player finds the quantity of loot distracting; replies recommend keeping useful gear rather than hoarding things for hypothetical sales. | Equip or salvage immediately; no backpack sorting, weight simulation or vendor backtracking. |
| [Steam: Please Change Appraisal Back, 2026 discussion](https://steamcommunity.com/app/371970/discussions/0/731406598414746778/) | Participants disagree about appraisal changes: saved appraisal progress helps some, while others still find it slow or dislike leaving valuable items behind. | Preserve interesting item decisions, remove real-time identification waits. Salvage gives an immediate use for unwanted gear. |
| [Steam: Barony single-player discussion, July 2024](https://steamcommunity.com/app/371970/discussions/0/4415299330253688230/) | Players enjoy solo exploration and class tactics. Others describe severe early deaths and confusing interactions between hunger and healing settings. | Solo-first rules; Midnight and Matinee modes explicitly state the numerical differences. Healing rules remain consistent. |
| [Steam: shops and inventory, 2026 discussion](https://steamcommunity.com/app/371970/discussions/0/565912359497129125/) | Players discuss the usefulness of gold but disagree about how much loot to retain; unlucky shop access can undermine the perceived value of currency. | A field kit is always accessible outside nearby combat. Gold has a guaranteed use: a 25-gold tonic. |
| [Shattered developer: boss redesign](https://shatteredpixel.com/blog/coming-soon-to-shattered-better-bosses.html) | The developer describes revisiting bosses' mechanical problems rather than merely increasing their stats. The search index exposed this summary; the direct article returned 403 during this session. | Three boss identities with different telegraphs; the final boss can summon understudies. The prototype still shares substantial AI machinery and needs deeper encounter design later. |

My interpretation: retain mastery, exploration and surprising builds; reduce chores and hidden rules. This supports a shorter, readable, solo browser experience. It does not imply that Barony or Shattered players all want a simplified game.

## Implemented scope

| Role | Identity | Class ability | Starting spell |
| --- | --- | --- | --- |
| Stunt Double | Durable melee | Second Take: adjacent damage plus an 8-point shield | Flashbulb |
| Illusionist | Spell damage | Practical Magic: strong targeted magic | Limelight |
| Noir Detective | Ranged damage | Deadeye: longer-range targeted shot | Freeze Frame |
| Scream Queen | Crowd control | Final Girl: nearby damage and stun | Movie Magic |
| Director | Tactical support | Cut! Reset!: nearby stuns and healing | Limelight |

Three five-floor acts:

1. **The Noir Backlot**, floors 1–5. Popcorn gremlins, paparazzi and silver-screen shades. The Censor marks a cross-shaped attack.
2. **Monster Studios**, floors 6–10. Stunt ghouls and celluloid ooze join the cast. The Practical Horror threatens a 3×3 area.
3. **The Last Premiere**, floors 11–15. Velvet sentinels guard the corrupted premiere. The Executive Producer uses area strikes and summons silver-screen understudies.

Each act ends with a sealed boss exit. Bosses drop a prop trunk, healing supplies and a festival star. Normal foes can drop equipment trunks or tonics. Floors contain trunks, gold, spellbooks, healing green rooms and an exit. Characters earn levels, permanent-for-the-run talent choices, stronger gear and new spells. Ending a run preserves festival stars, completed-take history, deepest scene and victory count; combat stats reset. Stars are a collection/achievement measure in this version, with no spending system or permanent stat grind.

Every visible tile, character, monster, prop, poster, icon and title illustration was authored from scratch in code. Sound cues are original synthesized tones, disabled by default. There are no external art, font or runtime CDN dependencies.

## Saves and website integration

- Existing WordPress arcade page: `/roxy-arcade/`.
- Game route: `/roxy-arcade/?roxy_game=final-cut`, enabled only on a singular page containing the existing arcade shortcode.
- Guests save locally under a guest-specific browser-storage key. Signed-in players have a separate key tied to their account.
- Signed-in autosave stores a versioned game/history payload in the current user's private WordPress metadata. The browser never chooses the owning account.
- Saves use the existing WordPress session and REST nonce, not a second login system. Responses and the game shell are non-cacheable.
- A revision check plus a connection-owned database lock prevents stale or simultaneous saves silently overwriting a newer take. The UI offers explicit device-versus-account resolution and retains a backup when loading a conflicting account take.
- An unavailable service keeps the device backup and reports the failure. Export/import provides portable recovery and an explicit guest-to-account migration path.
- This game does not submit scores to the original arcade leaderboard or trigger any prize, subscription, payment, or messaging workflow. Personal saves are browser-authored, not anti-cheat-verified records.

## Compatibility and next decisions

The simulation is independent of browser rendering and WordPress. The browser app uses Canvas, responsive HTML controls, pointer/touch-compatible clicks, keyboard input, and JSON saves. That provides a practical route to a later native app wrapper with an account-save adapter.

This is not an App Store package, installed PWA, offline-first service worker, controller build, accessibility-certified release, or multiplayer game. Mobile layout has been tested in Chromium at phone dimensions, not on physical iOS/Android devices or Safari.

Questions resolved for this experiment:

- **Real time or turns?** Turns: interruption-friendly, easier touch input, readable tactical choices.
- **15 or 20 floors?** 15: a complete three-act arc with three bosses, within the requested range.
- **Permanent power or run-based growth?** Strong growth within a run; history and festival stars across runs. All classes are available immediately. Cosmetic unlocks are a later option.
- **Hidden curses and equipment wear?** Leave them out initially; retain risk through combat position and resource spending.
- **Huge inventory?** Three equipped slots plus stacked consumables and a small spellbook. Compare/equip/salvage when you find a prop.
- **Login mandatory?** No. Guest play works immediately; the existing website account enables cloud saves.
- **What should the next investment be?** Human playtests of the first five floors, then item affixes/class synergies, richer set dressing and secret rooms, more distinct boss phases, cosmetic star rewards, actual mobile-device testing, and an installable/offline app shell if the core is fun.

The automated player knows the map and prioritizes survival, so its victories prove completion paths rather than difficulty balance or entertainment value. Human playtesting should determine pacing before this grows into a larger game.
