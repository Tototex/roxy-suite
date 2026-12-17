"use strict";

// One additional starting tonic on Premiere only, compared on matching seeds.
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const crypto = require("node:crypto");
const root = path.resolve(__dirname, "../..");
const enginePath = path.join(root, "includes/modules/arcade/final-cut/engine.js");
const source = fs.readFileSync(enginePath, "utf8");
const { simulate } = require("./balance.cjs");
const start = Number(process.argv[2] || 7101);
const count = Number(process.argv[3] || 30);
const classes = ["stunt", "illusion", "noir", "scream", "director"];
const copy = source.replace(
  'potions: relaxed ? 3 : difficulty === "premiere" && rules < 3 ? 1 : 2,',
  'potions: relaxed ? 3 : difficulty === "premiere" && rules < 3 ? 1 : difficulty === "premiere" && rules >= 4 ? 3 : 2,',
);
if (copy === source) throw new Error("Could not isolate the Premiere tonic variant");
const temp = fs.mkdtempSync(path.join(os.tmpdir(), "final-cut-premiere-tonic-"));
const candidatePath = path.join(temp, "engine.cjs");
fs.writeFileSync(candidatePath, copy);
const candidateEngine = require(candidatePath);
const results = {};
for (const [label, E] of [["baseline", require(enginePath)], ["plus_one_tonic", candidateEngine]]) {
  const runs = [];
  for (const id of classes)
    for (let seed = start; seed < start + count; seed++)
      runs.push(simulate(E, { id, seed, difficulty: "premiere", style: "tactical", maxTurns: 2400 }));
  results[label] = classes.map((id) => {
    const group = runs.filter((r) => r.id === id);
    return {
      class: id,
      attempts: group.length,
      wins: group.filter((r) => r.won).length,
      deaths: group.filter((r) => r.ended && !r.won).length,
      stalls: group.filter((r) => !r.ended).length,
      meanFloor: Number((group.reduce((sum, r) => sum + r.floor, 0) / group.length).toFixed(2)),
      meanPotionsRemaining: Number((group.reduce((sum, r) => sum + r.potions, 0) / group.length).toFixed(2)),
    };
  });
}
const report = {
  engineHash: crypto.createHash("sha256").update(source).digest("hex"),
  seedStart: start,
  seedCount: count,
  results,
};
const output = path.join(root, "output/final-cut", `rules4-premiere-tonic-${start}.json`);
fs.writeFileSync(output, JSON.stringify(report));
console.log(JSON.stringify({ output, engineHash: report.engineHash, results }));
