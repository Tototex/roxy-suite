"use strict";

const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const E = require("../../includes/modules/arcade/final-cut/engine.js");
const { simulate } = require("./balance.cjs");
const root = path.resolve(__dirname, "../..");
const seedStart = Number(process.argv[2] || 7101);
const seedCount = Number(process.argv[3] || 20);
const classes = E.CLASSES.map((c) => c.id);
const modes = ["standard", "premiere"];
const runs = [];
for (const difficulty of modes)
  for (const id of classes)
    for (let seed = seedStart; seed < seedStart + seedCount; seed++)
      runs.push(simulate(E, { id, seed, difficulty, style: "tactical", backtrack: true, maxTurns: 3000 }));
const groups = modes.flatMap((difficulty) => classes.map((id) => {
  const g = runs.filter((r) => r.difficulty === difficulty && r.id === id);
  return {
    difficulty,
    class: id,
    attempts: g.length,
    wins: g.filter((r) => r.won).length,
    deaths: g.filter((r) => r.ended && !r.won).length,
    stalls: g.filter((r) => !r.ended).length,
    meanFloor: Number((g.reduce((sum, r) => sum + r.floor, 0) / g.length).toFixed(2)),
    backtrackTrips: g.reduce((sum, r) => sum + r.debug.policyTrace.backtrackTrips, 0),
    backtrackBuys: g.reduce((sum, r) => sum + r.debug.policyTrace.backtrackBuys, 0),
    runsWithPurchase: g.filter((r) => r.debug.policyTrace.backtrackBuys > 0).length,
  };
}));
const report = {
  engineHash: crypto.createHash("sha256").update(fs.readFileSync(require.resolve("../../includes/modules/arcade/final-cut/engine.js"))).digest("hex"),
  policyHash: crypto.createHash("sha256").update(fs.readFileSync(require.resolve("./balance.cjs"))).digest("hex"),
  seedStart,
  seedCount,
  attempts: runs.length,
  groups,
  outcomes: runs.map((r) => ({ class: r.id, difficulty: r.difficulty, seed: r.seed, outcome: r.won ? "win" : r.ended ? "death" : "stall", floor: r.floor, turns: r.turns, hp: r.hp, potions: r.potions, focus: r.focus, ...r.debug.policyTrace })),
};
const output = path.join(root, "output/final-cut", `backtrack-study-${seedStart}.json`);
fs.writeFileSync(output, JSON.stringify(report));
console.log(JSON.stringify({ output, engineHash: report.engineHash, groups }));
