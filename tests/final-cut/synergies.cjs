"use strict";

// Contract checks for the rules-2 arena effects. These use public actions and
// inspect the resulting run; they deliberately do not invoke private helpers.
const assert = require("node:assert/strict");
const E = require("../../includes/modules/arcade/final-cut/engine.js");

let checks = 0;
const failures = [];
const check = (condition, label) => {
  checks++;
  if (!condition) failures.push(label);
};
const gear = (s, slot, effect) => {
  const item = E.ITEMS.find((i) => i.effect === effect);
  assert.ok(item, `missing declared item effect ${effect}`);
  s.equip[slot] = { name: item.name, power: 0, rarity: "Indie", effect };
};
const arena = (id = "stunt", seed = 121, floor = 1) => {
  const s = E.create(id, seed, "standard", 2);
  s.floor = floor;
  s.grid.fill(1);
  s.player = { x: 10, y: 10, shield: 0 };
  s.enemies = [];
  s.objects = [];
  s.pending = null;
  return s;
};
let serial = 0;
const foe = (s, extra = {}) => {
  const e = {
    id: `qa-${++serial}`,
    kind: "shade",
    x: 11,
    y: 10,
    hp: 100,
    maxHp: 100,
    atk: 8,
    range: 1,
    xp: 1,
    name: "QA shade",
    boss: false,
    alert: false,
    intent: null,
    stun: 0,
    phase: 0,
    ...extra,
  };
  s.enemies.push(e);
  return e;
};
const lastDamage = (s) => {
  const m = [...s.log]
    .reverse()
    .find((l) => /QA shade: −\d+ HP\./.test(l.text));
  assert.ok(m, "expected a QA shade damage event");
  return Number(m.text.match(/−(\d+) HP/)[1]);
};
const choosePending = (s, choice = "equip") => {
  assert.equal(s.pending?.type, "loot");
  return E.act(s, { type: "choose", choice });
};

// Metadata has one declared passive per playable role.
check(
  Object.keys(E.PASSIVES).length === E.CLASSES.length,
  "all classes declare a passive",
);
for (const c of E.CLASSES)
  check(
    typeof E.PASSIVES[c.id]?.name === "string",
    `${c.id} has a named passive`,
  );

// Equipment effect contracts.
{
  const plain = arena("stunt", 181),
    boosted = arena("stunt", 181);
  foe(plain);
  foe(boosted);
  gear(boosted, "weapon", "breakaway");
  plain.player.shield = boosted.player.shield = 2;
  E.act(plain, { type: "move", dx: 1, dy: 0 });
  E.act(boosted, { type: "move", dx: 1, dy: 0 });
  check(
    lastDamage(boosted) - lastDamage(plain) === 3,
    "Breakaway Maul adds exactly three damage while shielded",
  );
}
{
  const plain = arena("stunt", 182),
    boosted = arena("stunt", 182);
  const a = foe(plain),
    b = foe(boosted);
  gear(boosted, "weapon", "echo");
  a.stun = b.stun = 2;
  E.act(plain, { type: "move", dx: 1, dy: 0 });
  E.act(boosted, { type: "move", dx: 1, dy: 0 });
  check(
    lastDamage(boosted) - lastDamage(plain) === 4,
    "Echo Microphone adds exactly four melee damage to stunned foes",
  );
}
{
  const s = arena("illusion"),
    e = foe(s);
  gear(s, "weapon", "arc");
  s.spells = ["flare"];
  E.act(s, { type: "spell", spell: "flare", target: e.id });
  check(
    lastDamage(s) === 17,
    "Arc-light Staff adds three learned-spell damage",
  );
}
{
  const s = arena("noir"),
    target = foe(s, { x: 12, y: 10 }),
    splash = foe(s, { x: 13, y: 10 });
  gear(s, "weapon", "ricochet");
  const hp = splash.hp;
  E.act(s, { type: "skill", target: target.id });
  check(
    splash.hp === hp - 6,
    "Ricochet Revolver splashes a nearby target for six",
  );
}
{
  const s = arena("stunt"),
    e = foe(s, { hp: 1, maxHp: 1 });
  gear(s, "weapon", "blood");
  s.hp -= 10;
  E.act(s, { type: "move", dx: 1, dy: 0 });
  check(
    s.hp === s.maxHp - 8,
    "Vampire Prop Blade restores two health on melee kill",
  );
}
{
  const s = arena("director"),
    e = foe(s);
  gear(s, "wardrobe", "stunt");
  E.act(s, { type: "skill" });
  check(
    s.player.shield >= 3,
    "Crash-pad Vest grants at least three shield on skill use",
  );
}
{
  const s = arena("stunt"),
    e = foe(s, { x: 13, y: 10, kind: "paparazzi", range: 4 });
  gear(s, "wardrobe", "trench");
  e.intent = { tiles: [{ x: 10, y: 10 }], label: "FLASH SHOT" };
  const hp = s.hp;
  E.act(s, { type: "wait" });
  check(
    s.wardUsed && hp - s.hp === 1,
    "Noir Trench Coat leaves exactly one damage after armor and guard",
  );
  e.intent = { tiles: [{ x: 10, y: 10 }], label: "FLASH SHOT" };
  const afterFirst = s.hp;
  E.act(s, { type: "wait" });
  check(
    afterFirst - s.hp === 4,
    "Noir Trench Coat does not absorb the second armored, guarded hit in the scene",
  );
}
{
  const s = arena("stunt"),
    e = foe(s, { x: 13, y: 10, kind: "paparazzi", range: 4 });
  gear(s, "wardrobe", "mirror");
  s.mp = 0;
  e.intent = { tiles: [{ x: 10, y: 10 }], label: "FLASH SHOT" };
  E.act(s, { type: "move", dx: 0, dy: 1 });
  check(s.mp === 1, "Mirror Cape refunds one focus for dodging a telegraph");
  const mp = s.mp;
  e.intent = { tiles: [{ ...s.player }], label: "FLASH SHOT" };
  E.act(s, { type: "move", dx: 0, dy: 1 });
  check(s.mp === mp + 1, "Mirror Cape can refund again on a later turn");
}
{
  const plain = arena("stunt"),
    padded = arena("stunt");
  const a = foe(plain, { x: 13, y: 10, kind: "paparazzi", range: 4 });
  const b = foe(padded, { x: 13, y: 10, kind: "paparazzi", range: 4 });
  gear(padded, "wardrobe", "velvet");
  for (const s of [plain, padded]) {
    s.def = 0;
    s.hp -= 10;
    s.spells = ["mend"];
  }
  a.intent = b.intent = { tiles: [{ ...plain.player }], label: "FLASH SHOT" };
  E.act(plain, { type: "spell", spell: "mend" });
  E.act(padded, { type: "spell", spell: "mend" });
  const received = (s) =>
    Number(
      s.log
        .find((l) => l.text.includes("QA shade: you take"))
        ?.text.match(/take (\d+) damage/)?.[1],
    );
  check(
    received(plain) - received(padded) === 2,
    "Velvet Ward reduces ranged damage by two with no armor",
  );
}
{
  const plain = arena("stunt"),
    padded = arena("stunt");
  const a = foe(plain, { x: 13, y: 10, kind: "paparazzi", range: 4 });
  const b = foe(padded, { x: 13, y: 10, kind: "paparazzi", range: 4 });
  gear(padded, "wardrobe", "velvet");
  for (const s of [plain, padded]) {
    s.hp -= 10;
    s.spells = ["mend"];
  }
  a.intent = b.intent = { tiles: [{ ...plain.player }], label: "FLASH SHOT" };
  E.act(plain, { type: "spell", spell: "mend" });
  E.act(padded, { type: "spell", spell: "mend" });
  const received = (s) =>
    Number(
      s.log
        .find((l) => l.text.includes("QA shade: you take"))
        ?.text.match(/take (\d+) damage/)?.[1],
    );
  check(
    received(plain) === 7 && received(padded) === 5,
    "Velvet Ward subtracts two from ranged damage after armor",
  );
}
{
  const s = arena("illusion"),
    e = foe(s);
  gear(s, "wardrobe", "quickchange");
  s.spells = ["flare"];
  E.act(s, { type: "spell", spell: "flare", target: e.id });
  check(
    s.player.shield >= 3,
    "Quick-change Jacket grants shield after learned spell",
  );
}
{
  const s = arena("illusion"),
    e = foe(s, { hp: 1, maxHp: 1 });
  gear(s, "charm", "ghostlight");
  s.spells = ["flare"];
  s.hp -= 10;
  E.act(s, { type: "spell", spell: "flare", target: e.id });
  check(s.hp === s.maxHp - 7, "Ghostlight Locket heals three on magic kill");
}
{
  const plain = arena("director", 191),
    boosted = arena("director", 191);
  const a = foe(plain),
    b = foe(boosted);
  gear(boosted, "charm", "directors");
  a.stun = b.stun = 2;
  E.act(plain, { type: "move", dx: 1, dy: 0 });
  E.act(boosted, { type: "move", dx: 1, dy: 0 });
  check(
    lastDamage(boosted) - lastDamage(plain) === 3,
    "Director's Signet adds three damage to a stunned target",
  );
}
{
  const s = arena("stunt"),
    old = s.mp;
  gear(s, "charm", "golden");
  s.mp = 5;
  s.gold = 100;
  s.pending = {
    type: "loot",
    item: { slot: "weapon", name: "Test prop", power: 1, rarity: "Indie" },
  };
  choosePending(s, "store");
  s.floor=4;s.objects.push({type:"concession",x:s.player.x,y:s.player.y,sold:[],item:{slot:"weapon",name:"Counter prop",rarity:"Indie",power:1}});
  E.act(s,{type:"sellItem",index:0});
  check(
    s.mp === 8 && old === s.maxMp,
    "Golden Ticket restores three focus when selling at concessions",
  );
}
{
  const s = arena("illusion"),
    e = foe(s);
  gear(s, "charm", "moonstone");
  s.spells = ["flare"];
  const before = s.mp;
  E.act(s, { type: "spell", spell: "flare", target: e.id });
  check(
    s.mp === before - 2,
    "Moonstone Reel discounts the first learned spell by two",
  );
  const second = foe(s, { x: 12, y: 10 });
  const mp = s.mp;
  E.act(s, { type: "spell", spell: "flare", target: second.id });
  check(
    s.mp === mp - E.SPELLS.flare.cost,
    "Moonstone discount applies only once per scene",
  );
  s.floor++;
  E.generate(s);
  s.grid.fill(1);
  const nextSceneFoe = foe(s, { x: s.player.x + 1, y: s.player.y });
  const nextSceneMp = s.mp;
  E.act(s, { type: "spell", spell: "flare", target: nextSceneFoe.id });
  check(
    s.mp === nextSceneMp - 2,
    "Moonstone discount resets on the next scene",
  );
}
{
  const s = arena("stunt"),
    e = foe(s),
    start = s.mp;
  gear(s, "charm", "rhythm");
  s.mp = start - 5;
  for (let n = 0; n < 3; n++) E.act(s, { type: "move", dx: 1, dy: 0 });
  check(
    s.mp === start - 3,
    "Rhythm Reel restores two focus on every third melee hit",
  );
}

// Five passives must have observable game effects through ordinary actions.
{
  const s = arena("stunt"),
    e = foe(s);
  E.act(s, { type: "skill" });
  const hp = e.hp;
  E.act(s, { type: "move", dx: 1, dy: 0 });
  check(hp - e.hp >= 11, "Stunt Double Comeback primes next melee for +4");
}
{
  const s = arena("illusion"),
    e = foe(s, { x: 12, y: 10 });
  s.spells = ["flare"];
  E.act(s, { type: "skill", target: e.id });
  const before = e.hp;
  E.act(s, { type: "spell", spell: "flare", target: e.id });
  check(
    before - e.hp === 17,
    "Illusionist Spellweaver rewards alternating skill and spell",
  );
}
{
  const s = arena("noir"),
    e = foe(s, { x: 12, y: 10 });
  E.act(s, { type: "move", dx: 0, dy: 1 });
  const before = e.hp;
  E.act(s, { type: "skill", target: e.id });
  check(
    before - e.hp === 19,
    "Noir Detective Hit Your Mark adds four after movement",
  );
}
{
  const s = arena("scream"),
    e = foe(s);
  E.act(s, { type: "skill" });
  const before = e.hp;
  E.act(s, { type: "move", dx: 1, dy: 0 });
  check(
    before - e.hp >= 10,
    "Scream Queen Final Blow adds four melee damage to stunned foes",
  );
}
{
  const s = arena("director"),
    e = foe(s, { x: 12, y: 10 });
  s.spells = ["freeze"];
  E.act(s, { type: "spell", spell: "freeze", target: e.id });
  const before = s.mp;
  E.act(s, { type: "spell", spell: "freeze", target: e.id });
  check(
    s.mp === before - E.SPELLS.freeze.cost + 1,
    "Director Perfect Timing refunds one focus when damaging stunned foe",
  );
}

// Natural recovery is slow and turn-based, including guarding.
{
  const s = arena("stunt");
  s.mp = 0;
  for (let n = 0; n < 12; n++) E.act(s, { type: "wait" });
  check(s.mp === 2, "twelve turns naturally recover two focus");
  check(
    s.log.some((l) => l.text.includes("45%")),
    "wait grants its guard reduction",
  );
  const e = foe(s, { x: 11, y: 10, hp: 1, maxHp: 1 });
  E.act(s, { type: "move", dx: 1, dy: 0 });
  check(s.mp === 3, "a normal kill adds one focus to natural recovery");
}
{
  const s = arena("stunt");
  s.gold = 200;
  const gold = s.gold,
    potions = s.potions,
    turn = s.turn;
  const result = E.act(s, { type: "resupply" });
  check(
    !result.ok && s.gold === gold && s.potions === potions && s.turn === turn,
    "field-kit action is rejected without charging gold, tonic, or turn",
  );
}

// A boss is capped at two stun turns, and its delayed AoE gives a real escape action.
{
  const s = arena("noir", 232, 5),
    boss = foe(s, {
      x: 12,
      y: 10,
      kind: "boss",
      boss: true,
      hp: 200,
      maxHp: 200,
    });
  s.spells = ["freeze"];
  E.act(s, { type: "spell", spell: "freeze", target: boss.id });
  check(
    boss.stun === 1,
    "boss stun is capped at two turns including the casting turn",
  );
  const hp = s.hp;
  E.act(s, { type: "move", dx: 0, dy: 1 });
  check(
    boss.stun === 0 && s.hp === hp,
    "boss stun expires after its one remaining enemy turn",
  );
}
{
  const s = arena("stunt", 233, 5),
    boss = foe(s, {
      x: 10,
      y: 7,
      kind: "boss",
      boss: true,
      phase: 2,
      hp: 200,
      maxHp: 200,
    });
  E.act(s, { type: "wait" });
  check(
    boss.intent?.label === "CENSOR’S CROSS" && boss.intent.delay === 1,
    "boss area telegraph is delayed by one turn",
  );
  const hp = s.hp;
  E.act(s, { type: "move", dx: 0, dy: 1 });
  check(
    s.hp === hp && boss.intent?.delay === 0,
    "one escape move avoids the delayed boss area strike",
  );
}

// Co-located pickups are all collected even when one opens a modal choice.
for (const floor of [5, 10, 15]) {
  const s = arena("stunt", 400 + floor, floor),
    boss = foe(s, {
      kind: "boss",
      boss: true,
      x: 13,
      y: 10,
      hp: 200,
      maxHp: 200,
      phase: 2,
    });
  const hp = s.hp;
  E.act(s, { type: "wait" });
  check(
    boss.intent?.delay === 1,
    `scene ${floor}: large strike offers two moves`,
  );
  E.act(s, { type: "move", dx: 0, dy: -1 });
  check(s.hp === hp, `scene ${floor}: first escape move is safe`);
  E.act(s, { type: "move", dx: 0, dy: -1 });
  check(
    s.hp === hp && !boss.intent,
    `scene ${floor}: two moves fully evade the strike`,
  );
}
for (let seed = 1; seed <= 20; seed++)
  for (const floor of [5, 10, 15]) {
    const s = E.create("noir", seed);
    s.floor = floor;
    E.generate(s);
    const room = s.rooms.at(-1);
    check(
      s.enemies.filter(
        (e) =>
          e.x >= room.x &&
          e.x < room.x + room.w &&
          e.y >= room.y &&
          e.y < room.y + room.h,
      ).length === 1,
      `scene ${floor}: boss starts in a dedicated arena`,
    );
  }

{
  const s = arena("stunt");
  s.objects = [
    { type: "potion", x: 11, y: 10 },
    { type: "gold", x: 11, y: 10 },
    { type: "chest", x: 11, y: 10 },
  ];
  const potions = s.potions,
    gold = s.gold;
  E.act(s, { type: "move", dx: 1, dy: 0 });
  check(
    s.pending?.type === "loot" && s.potions === potions + 1 && s.gold > gold,
    "stacked potion and gold are collected before chest choice",
  );
  choosePending(s, "store");
  check(
    s.objects.length === 0 && s.pending === null,
    "remaining co-located pickups resolve after modal choice",
  );
}

// Imported equipment data must identify a real effect in its declared slot.
{
  const base = arena("stunt");
  const unknown = JSON.parse(JSON.stringify(base));
  unknown.equip.weapon.effect = "unknown-prop-effect";
  check(
    !E.valid(unknown),
    "unknown equipment effect is rejected during save validation",
  );
  const wrongSlot = JSON.parse(JSON.stringify(base));
  wrongSlot.equip.weapon.effect = "trench";
  wrongSlot.equip.weapon.name = "Noir Trench Coat";
  check(
    !E.valid(wrongSlot),
    "equipment effect in the wrong slot is rejected during save validation",
  );
}

// Automatic travel may only plan across explored tiles.
{
  const s = arena();
  s.seen.fill(0);
  s.seen[E.index(s, 10, 10)] = 1;
  s.seen[E.index(s, 12, 10)] = 1;
  check(
    E.path(s, s.player, { x: 12, y: 10 }, false, true) === null,
    "known-only travel cannot cross unrevealed floor",
  );
  s.seen[E.index(s, 11, 10)] = 1;
  check(
    E.path(s, s.player, { x: 12, y: 10 }, false, true)?.x === 11,
    "known-only travel uses a revealed route",
  );
}

// Legacy saves with absent rules metadata retain the original wait and class behavior.
{
  const s = arena("stunt", 234);
  s.rules = 1;
  for (const k of [
    "primed",
    "lastAction",
    "lastCast",
    "wardUsed",
    "openingCast",
    "guard",
    "dodgeTurn",
    "procTurn",
    "healTurn",
    "meleeHits",
    "resupplies",
    "exposed",
  ])
    delete s[k];
  check(E.valid(s), "rules-1 save without rules-2 fields remains valid");
  s.mp = 0;
  E.act(s, { type: "wait" });
  check(s.mp === 1, "legacy wait still restores one focus");
  const e = foe(s);
  E.act(s, { type: "skill" });
  const hp = e.hp;
  E.act(s, { type: "move", dx: 1, dy: 0 });
  check(
    hp - e.hp < E.stats(s).atk + 4,
    "legacy Stunt Double does not receive rules-2 Comeback bonus",
  );
  const withoutRules = { ...s };
  delete withoutRules.rules;
  check(
    E.valid(withoutRules),
    "save with absent rules field remains importable",
  );
}

console.log(
  JSON.stringify({
    checks,
    equipmentEffects: E.ITEMS.length,
    passives: Object.keys(E.PASSIVES).length,
    failures,
  }),
);
assert.deepEqual(failures, [], "rules-2 synergy contract failures");
