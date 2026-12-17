"use strict";

// Matched-seed current-rules4 Premiere experiments; the live engine is untouched.
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const crypto = require("node:crypto");
const root = path.resolve(__dirname, "../..");
const enginePath = path.join(root, "includes/modules/arcade/final-cut/engine.js");
const baseSource = fs.readFileSync(enginePath, "utf8");
const { simulate } = require("./balance.cjs");
const replaceOnce = (source, from, to) => {
  if (!source.includes(from)) throw new Error(`Missing engine fragment: ${from}`);
  return source.replace(from, to);
};
const screamFocus2 = replaceOnce(
  baseSource,
  'const focus=expedition(s)?3:2;',
  'const focus=expedition(s)&&s.difficulty==="premiere"?2:expedition(s)?3:2;',
);
const noHardHp = replaceOnce(
  baseSource,
  '(current(s) ? 1.08 : 1.15)',
  '(current(s) ? 1 : 1.15)',
);
const combined = replaceOnce(
  noHardHp,
  'const focus=expedition(s)?3:2;',
  'const focus=expedition(s)&&s.difficulty==="premiere"?2:expedition(s)?3:2;',
);
const candidates = { screamPremiereFocus2: screamFocus2, premiereEnemyHpBase: noHardHp, combined: combined };
const temp = fs.mkdtempSync(path.join(os.tmpdir(), "final-cut-premiere-variants-"));
const classes = ["stunt", "illusion", "noir", "scream", "director"];
const seedStarts = [7101, 7201];
const countPerBatch = Number(process.argv[2] || 30);
const results = {};
for (const [name, source] of Object.entries(candidates)) {
  const file = path.join(temp, `${name}.cjs`);
  fs.writeFileSync(file, source);
  const E = require(file);
  const runs = [];
  for (const start of seedStarts)
    for (const id of classes)
      for (let seed = start; seed < start + countPerBatch; seed++)
        runs.push(simulate(E, { id, seed, difficulty: "premiere", style: "tactical", maxTurns: 2400 }));
  results[name] = classes.map((id) => {
    const group = runs.filter((r) => r.id === id);
    return {
      class: id,
      attempts: group.length,
      wins: group.filter((r) => r.won).length,
      deaths: group.filter((r) => r.ended && !r.won).length,
      stalls: group.filter((r) => !r.ended).length,
      meanFloor: Number((group.reduce((sum, r) => sum + r.floor, 0) / group.length).toFixed(2)),
    };
  });
}
const report = {
  engineHash: crypto.createHash("sha256").update(baseSource).digest("hex"),
  policyHash: crypto.createHash("sha256").update(fs.readFileSync(path.join(__dirname, "balance.cjs"))).digest("hex"),
  seedStarts,
  countPerBatch,
  results,
};
const output = path.join(root, "output/final-cut", "premiere-variants-7101-7201.json");
fs.writeFileSync(output, JSON.stringify(report));
console.log(JSON.stringify({ output, engineHash: report.engineHash, results }));
