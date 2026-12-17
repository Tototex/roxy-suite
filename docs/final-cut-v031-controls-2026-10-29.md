# Final Cut 0.3.1 controls and audio

Music and sound effects now default to enabled. Audio starts on the first click or keypress. Saved explicit on/off choices are preserved; older saves without a music preference receive the enabled default. The sound-effects control is also visible on phone-size layouts.

Level-up and equipment dialogs support all four arrows, wrap between options, visibly highlight the focused choice, and use Enter to confirm. Required choices show a keyboard hint. Repeated Enter events cannot select an additional queued choice, and choice navigation does not move the player or consume dungeon turns.

Browser checks covered a fresh profile with both audio controls enabled; all arrow directions and wrapping; selecting Vitality; equipping and salvaging a prop; consecutive loot/level-up choices while holding Enter; unchanged dungeon turns; saved mute preferences after reload; missing legacy music preference; and the audio controls at 390 × 844. No browser errors were captured. JavaScript syntax and the existing 18 music/input checks passed. Game balance and engine files are unchanged.

Only `app.js` and `style.css` are deployed. Original production files are retained under `/home1/anrvxfmy/deploy-backups/final-cut-v031-20261029/`. Deployment verifies the previous live hashes, creates verified backups, then compares deployed and served assets with local source. No Git commit or push is included.
