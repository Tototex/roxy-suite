"use strict";
const assert = require("node:assert/strict");
const fs = require("node:fs"),
  path = require("node:path");
const Core = require("../../includes/modules/arcade/final-cut/engine.js");
const E={...Core,create:(id,seed,difficulty,rules=3)=>Core.create(id,seed,difficulty,rules)};
fs.mkdirSync(path.resolve(__dirname, "../../output/final-cut"), {
  recursive: true,
});
let checks = 0;
function check(ok, label) {
  assert.ok(ok, label);
  checks++;
}
const clone = (s) => JSON.parse(JSON.stringify(s));
for (let seed = 1; seed <= 50; seed++)
  for (let floor = 1; floor <= 15; floor++) {
    const s = E.create(E.CLASSES[seed % 5].id, seed);
    s.floor = floor;
    E.generate(s);
    check(E.valid(s), `valid save ${seed}/${floor}`);
    const seen = new Set([E.index(s, s.player.x, s.player.y)]),
      q = [s.player];
    for (let i = 0; i < q.length; i++)
      for (const [dx, dy] of [
        [1, 0],
        [-1, 0],
        [0, 1],
        [0, -1],
      ]) {
        const p = { x: q[i].x + dx, y: q[i].y + dy },
          key = E.index(s, p.x, p.y);
        if (E.walkable(s, p.x, p.y) && !seen.has(key)) {
          seen.add(key);
          q.push(p);
        }
      }
    check(
      s.grid.filter((v) => v === 1).length === seen.size,
      "all walkable tiles connected",
    );
    check(
      s.objects.every((o) => seen.has(E.index(s, o.x, o.y))),
      "all loot and exit reachable",
    );
    check(
      new Set(s.enemies.map((e) => E.index(s, e.x, e.y))).size ===
        s.enemies.length,
      "no enemy overlap",
    );
    check(
      s.enemies.filter((e) => e.boss).length === (floor % 5 === 0 ? 1 : 0),
      "boss cadence",
    );
    check(
      s.objects.some((o) => o.type === "chest") &&
        (floor !== 1 || s.objects.some((o) => o.type === "potion")),
      "opening chest and first-floor tonic guaranteed",
    );
  }
check(
  JSON.stringify(E.create("noir", 73)) === JSON.stringify(E.create("noir", 73)),
  "seed deterministic",
);
{
  const s = E.create("stunt", 441);
  for (let a = 0; a < s.grid.length; a += 13)
    for (let b = 0; b < s.grid.length; b += 29) {
      if (!s.grid[a] || !s.grid[b]) continue;
      const p = { x: a % s.w, y: Math.floor(a / s.w) },
        q = { x: b % s.w, y: Math.floor(b / s.w) };
      check(E.line(s, p, q) === E.line(s, q, p), "corner sightlines symmetric");
    }
}
function arena(id = "stunt") {
  const s = E.create(id, 100);
  // Retain the original mechanics contracts for already-saved classic takes.
  s.rules = 1;
  s.potions = 3;
  s.grid.fill(1);
  s.player = { x: 10, y: 10, shield: 0 };
  s.enemies = [];
  s.objects = [];
  s.pending = null;
  return s;
}
function enemy(s, extra = {}) {
  const e = {
    id: "test",
    kind: "shade",
    x: 11,
    y: 10,
    hp: 100,
    maxHp: 100,
    atk: 8,
    range: 1,
    xp: 7,
    name: "Test shade",
    boss: false,
    alert: true,
    intent: null,
    stun: 0,
    phase: 0,
    ...extra,
  };
  s.enemies.push(e);
  return e;
}
{
  const s = arena(),
    e = enemy(s),
    hp = s.hp;
  E.act(s, { type: "wait" });
  check(s.hp === hp && e.intent, "first strike is telegraphed");
  E.act(s, { type: "move", dx: 0, dy: 1 });
  check(s.hp === hp && !e.intent, "leaving telegraph avoids damage");
  E.act(s, { type: "move", dx: 0, dy: -1 });
  E.act(s, { type: "wait" });
  check(s.hp < hp, "remaining on telegraph takes damage");
}
{
  const s = arena(),
    before = clone(s);
  check(
    !E.act(s, { type: "move", dx: 2, dy: 0 }).ok && s.turn === before.turn,
    "invalid movement costs no turn",
  );
  s.hp -= 20;
  E.act(s, { type: "potion" });
  check(s.hp === s.maxHp && s.potions === 2, "tonic heals and consumes one");
  const turn = s.turn;
  E.act(s, { type: "potion" });
  check(s.turn === turn && s.potions === 2, "full-health tonic not wasted");
  s.mp = 0;
  check(!E.act(s, { type: "skill" }).ok, "insufficient mana rejected");
  E.act(s, { type: "wait" });
  check(s.mp === 1, "waiting restores focus");
}
for (const c of E.CLASSES) {
  const s = arena(c.id),
    e = enemy(s),
    hp = e.hp;
  check(
    E.act(s, { type: "skill", target: e.id }).ok,
    `${c.id} class skill works`,
  );
  check(s.mp === c.mp - c.cost, `${c.id} class cost`);
  check(
    c.id === "director" ? s.enemies[0].stun > 0 : e.hp < hp,
    `${c.id} class effect`,
  );
}
for (const spell of Object.keys(E.SPELLS)) {
  const s = arena("illusion"),
    e = enemy(s);
  s.spells = [spell];
  s.hp -= 20;
  check(E.act(s, { type: "spell", spell, target: e.id }).ok, `${spell} casts`);
  check(
    s.mp === s.maxMp - E.SPELLS[spell].cost,
    `${spell} charges exact focus`,
  );
}
{
  const s = arena();
  E.act(s, { type: "skill" });
  E.act(s, { type: "skill" });
  check(s.player.shield === 8, "stunt shield cannot be stacked by waiting");
  s.gold = 50;
  const fieldKitState = { gold: s.gold, potions: s.potions, turn: s.turn };
  check(
    !E.act(s, { type: "resupply" }).ok &&
      s.gold === fieldKitState.gold &&
      s.potions === fieldKitState.potions &&
      s.turn === fieldKitState.turn,
    "removed field kit is rejected without charging gold, tonic, or turn",
  );
  enemy(s);
  const combatKitState = { gold: s.gold, potions: s.potions, turn: s.turn };
  check(
    !E.act(s, { type: "resupply" }).ok &&
      s.gold === combatKitState.gold &&
      s.potions === combatKitState.potions &&
      s.turn === combatKitState.turn,
    "removed field kit stays rejected during combat without side effects",
  );
  const bad = clone(s);
  bad.enemies[0].intent = { tiles: "broken" };
  check(!E.valid(bad), "broken enemy intent rejected before import");
  bad.enemies = [];
  bad.pending = { type: "loot", item: { slot: "oops" } };
  check(!E.valid(bad), "broken pending choice rejected before import");
}
for (const floor of [5, 10, 15]) {
  const s = arena();
  s.floor = floor;
  const e = enemy(s, { boss: true, phase: 2 });
  E.act(s, { type: "wait" });
  check(
    e.intent.tiles.length === (floor === 5 ? 5 : 9),
    `boss ${floor} telegraph shape`,
  );
  if (floor === 15)
    check(s.enemies.length === 2, "executive summons an understudy");
}
{
  const s = arena("noir"),
    e = enemy(s, { x: 18 });
  const mp = s.mp;
  check(
    !E.act(s, { type: "skill", target: e.id }).ok && s.mp === mp,
    "out-of-range target does not spend focus",
  );
  e.x = 12;
  s.grid[E.index(s, 11, 10)] = 0;
  check(!E.act(s, { type: "skill", target: e.id }).ok, "wall blocks targeting");
}
{
  const s = arena();
  s.xp = s.nextXp;
  E.act(s, { type: "wait" });
  check(
    s.pending.type === "talent" && s.level === 2,
    "experience produces level-up choice",
  );
  const turn = s.turn;
  check(
    !E.act(s, { type: "wait" }).ok && s.turn === turn,
    "choice pauses world",
  );
  const hp = s.maxHp;
  E.act(s, { type: "choose", choice: "vitality" });
  check(
    s.maxHp === hp + 10 && s.def === 3,
    "vitality applies health and armor",
  );
  s.pending = {
    type: "loot",
    item: { slot: "weapon", name: "Fixture blade", power: 3, rarity: "Studio" },
  };
  E.act(s, { type: "choose", choice: "equip" });
  check(
    s.equip.weapon.power === 3 && E.stats(s).atk >= 10,
    "equipment modifies combat",
  );
  s.pending = {
    type: "loot",
    item: { slot: "charm", name: "Charm", power: 2, rarity: "Studio" },
  };
  const beforeGold=s.gold;
  E.act(s, { type: "choose", choice: "store" });
  check(s.gold === beforeGold && s.inventory.at(-1).power===2, "storing gear never awards remote gold");
  s.equip.charm.power = 2;
  check(
    E.stats(s).magic === 2,
    "charm spell power matches the displayed item bonus",
  );
  s.talents.arcana = 1;
  check(
    E.stats(s).magic === 5,
    "arcana talent adds its displayed three spell power",
  );
}
{
  const s = arena();
  s.floor = 5;
  s.objects = [{ type: "exit", ...s.player }];
  const e = enemy(s, { boss: true, hp: 1 });
  check(!E.act(s, { type: "descend" }).ok, "living boss seals stairs");
  E.act(s, { type: "move", dx: 1, dy: 0 });
  check(
    s.bosses === 1 && s.stars === 1 && s.potions === 5,
    "boss reward persisted",
  );
  s.pending = null;
  E.act(s, { type: "descend" });
  check(s.floor === 6 && E.valid(s), "next chapter generates a valid save");
  s.floor = 15;
  s.enemies = [];
  s.objects = [{ type: "exit", ...s.player }];
  E.act(s, { type: "descend" });
  check(
    s.won && s.ended && s.stars === 4,
    "final exit wins with festival reward",
  );
  const turns = s.turn;
  check(
    !E.act(s, { type: "wait" }).ok && s.turn === turns,
    "ended run is immutable",
  );
}
{
  const s = arena();
  s.hp = 1;
  enemy(s, { intent: { tiles: [{ ...s.player }], label: "STRIKE" } });
  E.act(s, { type: "wait" });
  check(s.ended && s.hp === 0, "lethal damage ends run");
  check(
    E.valid(JSON.parse(JSON.stringify(s))),
    "death survives save roundtrip",
  );
  check(!E.valid({ version: 1 }), "corrupt save rejected");
  const bad = clone(E.create());
  bad.grid = [];
  check(!E.valid(bad), "truncated map rejected");
}
// Real gameplay bot: uses only legal actions, never adjusts health, equipment or map.
function play(id, seed, difficulty = "matinee") {
  const s = E.create(id, seed, difficulty);
  let steps = 0;
  while (!s.ended && steps++ < 10000) {
    if(s.pending?.type==="loot" && (s.inventory||[]).length>=E.INVENTORY_LIMIT){E.act(s,{type:"dropItem",index:0});continue;}
    if (s.pending) {
      E.act(s, {
        type: "choose",
        choice:
          s.pending.type === "talent"
            ? s.talents.vitality < 4
              ? "vitality"
              : "power"
            : s.pending.item.power > s.equip[s.pending.item.slot].power
              ? "equip"
              : "leave",
      });
      continue;
    }
    if (s.hp < s.maxHp * 0.55 && s.potions) {
      E.act(s, { type: "potion" });
      continue;
    }
    const v = E.visible(s),
      foes = [...s.enemies],
      e = foes[0];
    const threatened = s.enemies.some((e) =>
      e.intent?.tiles.some((p) => E.dist(p, s.player) === 0),
    );
    if (
      e &&
      threatened &&
      steps < 3000 &&
      s.turn % 3 !== 0 &&
      !(E.dist(e, s.player) === 1 && e.hp <= E.stats(s).atk)
    ) {
      let dodged = false;
      for (const [dx, dy] of [
        [0, 1],
        [1, 0],
        [0, -1],
        [-1, 0],
      ]) {
        const p = { x: s.player.x + dx, y: s.player.y + dy };
        if (
          E.walkable(s, p.x, p.y) &&
          !s.enemies.some(
            (e) =>
              E.dist(e, p) === 0 ||
              e.intent?.tiles.some((t) => E.dist(t, p) === 0),
          )
        ) {
          E.act(s, { type: "move", dx, dy });
          dodged = true;
          break;
        }
      }
      if (dodged) continue;
    }
    if (e) {
      if (
        s.mp >= E.CLASSES.find((c) => c.id === id).cost &&
        (id === "noir" || id === "illusion") &&
        E.dist(e, s.player) <= (id === "noir" ? 7 : 6) &&
        E.line(s, s.player, e) &&
        v.has(E.index(s, e.x, e.y))
      ) {
        E.act(s, { type: "skill", target: e.id });
        continue;
      }
      if (
        s.mp >= 5 &&
        E.dist(e, s.player) <= 2 &&
        ["stunt", "scream", "director"].includes(id)
      ) {
        E.act(s, { type: "skill", target: e.id });
        continue;
      }
      if (E.dist(e, s.player) === 1) {
        E.act(s, { type: "move", dx: e.x - s.player.x, dy: e.y - s.player.y });
        continue;
      }
    }
    let goals = e ? [e] : s.objects.filter((o) => !["exit","concession"].includes(o.type));
    if (!goals.length)
      goals = e ? [e] : s.objects.filter((o) => o.type === "exit");
    const goal = goals[0];
    if (goal && E.dist(goal, s.player) === 0 && goal.type === "exit") {
      E.act(s, { type: "descend" });
      continue;
    }
    const next = goal ? E.path(s, s.player, goal, true) : null;
    if (next) {
      E.act(s, {
        type: "move",
        dx: next.x - s.player.x,
        dy: next.y - s.player.y,
      });
    } else E.act(s, { type: "wait" });
  }
  return {
    class: id,
    seed,
    difficulty,
    floor: s.floor,
    won: s.won,
    ended: s.ended,
    turns: s.turn,
    hp: s.hp,
    steps,
    level: s.level,
  };
}
const runs = [];
for (const c of E.CLASSES)
  for (let n = 1; n <= 3; n++) {
    runs.push(play(c.id, 300 + n));
    runs.push(play(c.id, 500 + n, "standard"));
  }

check(
  runs.every((r) => r.ended),
  "all gameplay simulations reach a real ending",
);
check(
  runs.some((r) => r.won),
  "at least one complete legal 15-floor victory",
);
console.log(
  JSON.stringify(
    {
      checks,
      generatedFloors: 750,
      legalRuns: runs.length,
      victories: runs.filter((r) => r.won).length,
      byMode: ["standard", "matinee"].map((difficulty) => ({
        difficulty,
        runs: runs.filter((r) => r.difficulty === difficulty).length,
        victories: runs.filter((r) => r.difficulty === difficulty && r.won)
          .length,
      })),
    },
    null,
    2,
  ),
);
fs.writeFileSync(
  path.resolve(__dirname, "../../output/final-cut/engine-results.json"),
  JSON.stringify({ checks, generatedFloors: 750, runs }, null, 2),
);
fs.writeFileSync(
  path.resolve(__dirname, "../../output/final-cut/valid-profile.json"),
  JSON.stringify({
    version: 1,
    run: E.create("stunt", 120),
    meta: { runs: 0, bestFloor: 0, victories: 0, stars: 0, recorded: [] },
    settings: { sound: false },
  }),
);
