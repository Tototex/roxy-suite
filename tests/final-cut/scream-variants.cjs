"use strict";

// Isolated Scream balance study. Engine candidates and the cost-aware player
// policy are copied to the OS temp directory; the live engine is never edited.
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const crypto = require("node:crypto");

const root = path.resolve(__dirname, "../..");
const enginePath = path.join(root, "output/final-cut/engine-rules3-v04-baseline.js");
const policyPath = path.join(__dirname, "balance.cjs");
const engineSource = fs.readFileSync(enginePath, "utf8");
const policySource = fs.readFileSync(policyPath, "utf8");
const temp = fs.mkdtempSync(path.join(os.tmpdir(), "final-cut-scream-study-"));

function replaceOnce(source, from, to, label) {
  if (!source.includes(from)) throw new Error(`Missing source fragment for ${label}`);
  return source.replace(from, to);
}

const engines = {
  baseline: engineSource,
  bossStunPlusOne: replaceOnce(
    engineSource,
    "e.stun = modern(s) && e.boss ? Math.min(2, turns) : turns;",
    'e.stun = modern(s) && e.boss ? Math.min(current(s) && s.classId === "scream" ? 3 : 2, turns) : turns;',
    "Scream boss stun window",
  ),
  followupHealingPlusOne: replaceOnce(
    engineSource,
    "grantFocus(s, 2); s.hp = Math.min(s.maxHp, s.hp + 1); s.comboTurn = s.turn + 1;",
    "grantFocus(s, 2); s.hp = Math.min(s.maxHp, s.hp + 2); s.comboTurn = s.turn + 1;",
    "Scream follow-up sustain",
  ),
  echoDamagePlusOne: replaceOnce(
    engineSource,
    'if (has(s, "echo") && e.stun > 0) amount += 4;',
    'if (has(s, "echo") && e.stun > 0) amount += 5;',
    "Echo Microphone damage",
  ),
  screamSkillCostMinusOne: replaceOnce(
    engineSource,
    'base = type === "spell" ? SPELLS[key]?.cost : current(s) && s.classId === "scream" ? 4 : c.cost;',
    'base = type === "spell" ? SPELLS[key]?.cost : current(s) && s.classId === "scream" ? 3 : c.cost;',
    "Scream skill cost",
  ),
  followupFocusPlusOne: replaceOnce(
    engineSource,
    "grantFocus(s, 2); s.hp = Math.min(s.maxHp, s.hp + 1); s.comboTurn = s.turn + 1;",
    "grantFocus(s, 3); s.hp = Math.min(s.maxHp, s.hp + 1); s.comboTurn = s.turn + 1;",
    "Scream follow-up focus",
  ),
  screamMarkedFollowup: replaceOnce(
    replaceOnce(
      replaceOnce(
        replaceOnce(
          replaceOnce(
            replaceOnce(
              engineSource,
              'if (has(s, "echo") && e.stun > 0) amount += 4;',
              'if (has(s, "echo") && (e.stun > 0 || e.exposed > 0)) amount += 4;',
              "Echo exposed follow-up",
            ),
            'if (e.stun > 0 && has(s, "directors")) amount += 3;',
            'if ((e.stun > 0 || e.exposed > 0) && has(s, "directors")) amount += 3;',
            "Signet exposed follow-up",
          ),
          'if (s.classId === "scream" && e.stun > 0) {',
          'if (s.classId === "scream" && (e.stun > 0 || e.exposed > 0)) {',
          "Scream exposed follow-up",
        ),
        "grantFocus(s, 2); s.hp = Math.min(s.maxHp, s.hp + 1); s.comboTurn = s.turn + 1;",
        "grantFocus(s, 2); s.hp = Math.min(s.maxHp, s.hp + (e.exposed > 0 ? 3 : 1)); s.comboTurn = s.turn + 1; if (e.exposed > 0) e.exposed = 0;",
        "Scream marked heal",
      ),
      "      if (e.stun > 0) {\n        e.stun--;",
      "      if (e.exposed > 0) e.exposed--;\n      if (e.stun > 0) {\n        e.stun--;",
      "Expose mark duration",
    ),
    "            stun(s, v, current(s) ? 3 : 2);\n            hit(s, v, 10 + magic, \"skill\");",
    "            stun(s, v, current(s) ? 3 : 2);\n            v.exposed = 3;\n            hit(s, v, 10 + magic, \"skill\");",
    "Mark affected Scream targets",
  ),
};

let legacyPolicy = replaceOnce(
  policySource,
  'if (s.mp >= E.castCost(s, "skill")) {',
  "if (s.mp >= c.cost) {",
  "legacy skill eligibility",
);
legacyPolicy = replaceOnce(
  legacyPolicy,
  'const minimumFocus = E.castCost(s, "skill");',
  `const minimumFocus = s.rules >= 3 && s.lastAction === "step"
            ? c.cost - 1
            : c.cost;`,
  "legacy Noir focus discount",
);
legacyPolicy = replaceOnce(
  legacyPolicy,
  's.mp >= E.castCost(s, "skill"))\n            ability = true;',
  's.mp >= c.cost - 1)\n            ability = true;',
  "legacy Noir skill gate",
);

function writeTemp(name, source) {
  const file = path.join(temp, `${name}.cjs`);
  fs.writeFileSync(file, source);
  return file;
}

const loaded = {};
for (const [name, source] of Object.entries(engines)) {
  const file = writeTemp(`engine-${name}`, source);
  loaded[name] = require(file);
}
const policies = {
  legacy: require(writeTemp("balance-legacy", legacyPolicy)),
  costAware: require(writeTemp("balance-cost-aware", policySource)),
  markedFollowup: require(writeTemp(
    "balance-marked-followup",
    replaceOnce(
      replaceOnce(
        policySource,
        'id === "scream" && e?.stun > 0 && E.dist(e, s.player) === 1',
        'id === "scream" && (e?.stun > 0 || e?.exposed > 0) && E.dist(e, s.player) === 1',
        "Follow marked target into melee",
      ),
      'const fresh = inRange.some((v) => !v.stun);',
      'const fresh = inRange.some((v) => !v.stun && !v.exposed);',
      "Do not recast on exposed target",
    ),
  )),
};

const modes = ["matinee", "standard", "premiere"];
const seedStart = Number(process.argv[2] || 6301);
const seedCount = Number(process.argv[3] || 30);
const seeds = Array.from({ length: seedCount }, (_, i) => seedStart + i);
const studies = [
  ["baseline_legacy_policy", "baseline", "legacy"],
  ["baseline_cost_aware_policy", "baseline", "costAware"],
  ["scream_boss_stun_plus_one", "bossStunPlusOne", "costAware"],
  ["scream_followup_heal_plus_one", "followupHealingPlusOne", "costAware"],
  ["echo_melee_bonus_plus_one", "echoDamagePlusOne", "costAware"],
  ["scream_skill_cost_minus_one", "screamSkillCostMinusOne", "costAware"],
  ["scream_followup_focus_plus_one", "followupFocusPlusOne", "costAware"],
  ["scream_marked_followup", "screamMarkedFollowup", "markedFollowup"],
];

const variants = {};
for (const [label, engineKey, policyKey] of studies) {
  const E = loaded[engineKey];
  const { simulate } = policies[policyKey];
  const runs = [];
  for (const difficulty of modes)
    for (const seed of seeds)
      runs.push(
        simulate(E, {
          id: "scream",
          seed,
          difficulty,
          style: "tactical",
          maxTurns: 2400,
        }),
      );
  variants[label] = {
    engineVariant: engineKey,
    policyVariant: policyKey,
    groups: modes.map((difficulty) => {
      const group = runs.filter((r) => r.difficulty === difficulty);
      return {
        difficulty,
        attempts: group.length,
        wins: group.filter((r) => r.won).length,
        deaths: group.filter((r) => r.ended && !r.won).length,
        stalls: group.filter((r) => !r.ended).length,
        meanFloor: Number(
          (group.reduce((sum, r) => sum + r.floor, 0) / group.length).toFixed(2),
        ),
        meanBosses: Number(
          (group.reduce((sum, r) => sum + r.bosses, 0) / group.length).toFixed(2),
        ),
        meanSkills: Number(
          (group.reduce((sum, r) => sum + r.skills, 0) / group.length).toFixed(1),
        ),
        meanSpells: Number(
          (group.reduce((sum, r) => sum + r.spells, 0) / group.length).toFixed(1),
        ),
        meanHeals: Number(
          (group.reduce((sum, r) => sum + r.heals, 0) / group.length).toFixed(1),
        ),
      };
    }),
    outcomes: runs.map((r) => ({
      seed: r.seed,
      difficulty: r.difficulty,
      outcome: r.won ? "win" : r.ended ? "death" : "stall",
      floor: r.floor,
      turns: r.turns,
      hp: r.hp,
      focus: r.focus,
      potions: r.potions,
      bosses: r.bosses,
      skills: r.skills,
      spells: r.spells,
      heals: r.heals,
      gear: Object.fromEntries(
        Object.entries(r.equipment).map(([slot, item]) => [slot, item?.effect || null]),
      ),
      lastEvents: r.debug.log,
    })),
  };
}

const report = {
  baselineEngineHash: crypto
    .createHash("sha256")
    .update(engineSource)
    .digest("hex"),
  legacyPolicyHash: crypto
    .createHash("sha256")
    .update(legacyPolicy)
    .digest("hex"),
  costAwarePolicyHash: crypto
    .createHash("sha256")
    .update(policySource)
    .digest("hex"),
  seedStart,
  seedCount,
  modes,
  variants,
};
const out = path.join(root, "output/final-cut", `scream-variants-${seedStart}.json`);
fs.mkdirSync(path.dirname(out), { recursive: true });
fs.writeFileSync(out, JSON.stringify(report));
console.log(
  JSON.stringify({
    out,
    baselineEngineHash: report.baselineEngineHash,
    seedStart,
    seedCount,
    results: Object.fromEntries(
      Object.entries(variants).map(([name, value]) => [name, value.groups]),
    ),
  }),
);
