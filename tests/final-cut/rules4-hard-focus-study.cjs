"use strict";

// Compare +1 focus on each newly reached Premiere floor, on matching seeds.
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
const from = "s.hp=Math.min(s.maxHp,s.hp+heal);grantFocus(s,4);";
const copy = source.replace(from, 's.hp=Math.min(s.maxHp,s.hp+heal);grantFocus(s,s.difficulty==="premiere"?5:4);');
if (copy === source) throw new Error("Could not isolate the Premiere focus variant");
const temp = fs.mkdtempSync(path.join(os.tmpdir(), "final-cut-premiere-focus-"));
const candidatePath = path.join(temp, "engine.cjs");
fs.writeFileSync(candidatePath, copy);
const candidateEngine = require(candidatePath);
const results = {};
for (const [label, E] of [["baseline", require(enginePath)], ["plus_one_floor_focus", candidateEngine]]) {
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
      meanFocus: Number((group.reduce((sum, r) => sum + r.focus, 0) / group.length).toFixed(2)),
    };
  });
}
const report = {
  engineHash: crypto.createHash("sha256").update(source).digest("hex"),
  seedStart: start,
  seedCount: count,
  results,
};
const output = path.join(root, "output/final-cut", `rules4-premiere-focus-${start}.json`);
fs.writeFileSync(output, JSON.stringify(report));
console.log(JSON.stringify({ output, engineHash: report.engineHash, results }));
