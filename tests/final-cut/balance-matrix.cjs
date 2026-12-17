"use strict";

// Seeded tactical-policy matrix. Stalls remain separate from actual deaths or wins.
const E = require("../../includes/modules/arcade/final-cut/engine.js");
const { simulate } = require("./balance.cjs");
const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");

const classes = E.CLASSES.map((c) => c.id);
const difficulties = ["matinee", "standard", "premiere"];
const seedStart = Number(process.argv[2] || 3201);
const seedCount = Number(process.argv[3] || 10);
if (!Number.isInteger(seedStart) || !Number.isInteger(seedCount) || seedCount < 1)
  throw new Error("Usage: node balance-matrix.cjs [seedStart] [seedCount]");
const seeds = Array.from({ length: seedCount }, (_, i) => seedStart + i);
const runs = [];

for (const difficulty of difficulties)
  for (const id of classes)
    for (const seed of seeds)
      runs.push(
        simulate(E, {
          id,
          seed,
          difficulty,
          style: "tactical",
          maxTurns: 2400,
        }),
      );

const groups = difficulties.flatMap((difficulty) =>
  classes.map((id) => {
    const group = runs.filter((r) => r.difficulty === difficulty && r.id === id);
    const floors = group.map((r) => r.floor).sort((a, b) => a - b);
    return {
      difficulty,
      class: id,
      attempts: group.length,
      wins: group.filter((r) => r.won).length,
      deaths: group.filter((r) => r.ended && !r.won).length,
      stalls: group.filter((r) => !r.ended).length,
      reach5: group.filter((r) => r.floor >= 5).length,
      reach8: group.filter((r) => r.floor >= 8).length,
      medianFloor: floors[Math.floor(floors.length / 2)],
      meanFloor: Number(
        (floors.reduce((sum, floor) => sum + floor, 0) / floors.length).toFixed(1),
      ),
      meanTurns: Math.round(group.reduce((sum, r) => sum + r.turns, 0) / group.length),
      meanBosses: Number(
        (group.reduce((sum, r) => sum + r.bosses, 0) / group.length).toFixed(1),
      ),
    };
  }),
);

const report = {
  engineRules: E.create("stunt", 1).rules,
  engineHash: crypto
    .createHash("sha256")
    .update(fs.readFileSync(require.resolve("../../includes/modules/arcade/final-cut/engine.js")))
    .digest("hex"),
  policy: "tactical",
  seedStart,
  seedCount,
  seeds,
  attempts: runs.length,
  groups,
  outcomes: runs.map((r) => ({
    class: r.id,
    difficulty: r.difficulty,
    seed: r.seed,
    floor: r.floor,
    outcome: r.won ? "win" : r.ended ? "death" : "stall",
    turns: r.turns,
    level: r.level,
    bosses: r.bosses,
    hp: r.hp,
    potions: r.potions,
    focus: r.focus,
    skills: r.skills,
    spells: r.spells,
    heals: r.heals,
    guards: r.guards,
    dodges: r.dodges,
    meleeKills: r.melee,
    gear: Object.fromEntries(Object.entries(r.equipment).map(([slot, item]) => [slot, item?.name || null])),
  })),
};
const outputDir = path.resolve(__dirname, "../../output/final-cut");
fs.mkdirSync(outputDir, { recursive: true });
const outputPath = path.join(outputDir, `matrix-v03-${seedStart}.json`);
fs.writeFileSync(outputPath, `${JSON.stringify(report)}\n`);
console.log(JSON.stringify({ outputPath, ...report }));
