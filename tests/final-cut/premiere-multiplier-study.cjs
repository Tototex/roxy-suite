"use strict";

// Premiere enemy-health multipliers with the requested Scream +2 focus passive.
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const crypto = require("node:crypto");
const root = path.resolve(__dirname, "../..");
const enginePath = path.join(root, "includes/modules/arcade/final-cut/engine.js");
const baseSource = fs.readFileSync(enginePath, "utf8");
const { simulate } = require("./balance.cjs");
if (!baseSource.includes('const focus=expedition(s)&&s.difficulty!=="premiere"?3:2;'))
  throw new Error("Expected current engine with hard Scream follow-up focus 2");
const candidates = {
  baselineHp108Scream2: baseSource,
  hp107Scream2: baseSource.replace('(current(s) ? 1.08 : 1.15)', '(current(s) ? 1.07 : 1.15)'),
  hp106Scream2: baseSource.replace('(current(s) ? 1.08 : 1.15)', '(current(s) ? 1.06 : 1.15)'),
};
if (candidates.hp107Scream2 === baseSource || candidates.hp106Scream2 === baseSource)
  throw new Error("Candidate multiplier replacement failed");
const temp = fs.mkdtempSync(path.join(os.tmpdir(), "final-cut-premiere-multiplier-"));
const classes = ["stunt", "illusion", "noir", "scream", "director"];
const starts = [7101, 7201];
const count = Number(process.argv[2] || 30);
const results = {};
for (const [name, source] of Object.entries(candidates)) {
  const file = path.join(temp, `${name}.cjs`);
  fs.writeFileSync(file, source);
  const E = require(file);
  const runs = [];
  for (const start of starts)
    for (const id of classes)
      for (let seed = start; seed < start + count; seed++)
        runs.push(simulate(E, { id, seed, difficulty: "premiere", style: "tactical", maxTurns: 2400 }));
  results[name] = classes.map((id) => {
    const g = runs.filter((r) => r.id === id);
    return {
      class: id,
      attempts: g.length,
      wins: g.filter((r) => r.won).length,
      deaths: g.filter((r) => r.ended && !r.won).length,
      stalls: g.filter((r) => !r.ended).length,
      meanFloor: Number((g.reduce((sum, r) => sum + r.floor, 0) / g.length).toFixed(2)),
    };
  });
}
const report = {
  engineHash: crypto.createHash("sha256").update(baseSource).digest("hex"),
  policyHash: crypto.createHash("sha256").update(fs.readFileSync(path.join(__dirname, "balance.cjs"))).digest("hex"),
  starts,
  countPerStart: count,
  results,
};
const output = path.join(root, "output/final-cut", "premiere-multiplier-study-7101-7201.json");
fs.writeFileSync(output, JSON.stringify(report));
console.log(JSON.stringify({ output, engineHash: report.engineHash, results }));
