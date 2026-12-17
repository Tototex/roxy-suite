"use strict";

// Compare resource-only rules4 variants in isolated temporary engine copies.
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const crypto = require("node:crypto");
const root = path.resolve(__dirname, "../..");
const enginePath = path.join(root, "includes/modules/arcade/final-cut/engine.js");
const engineSource = fs.readFileSync(enginePath, "utf8");
const policyPath = path.join(__dirname, "balance.cjs");
const { simulate } = require(policyPath);
const temp = fs.mkdtempSync(path.join(os.tmpdir(), "final-cut-rules4-recovery-"));
const replaceOnce = (source, from, to) => {
  if (!source.includes(from)) throw new Error(`Missing expected engine text: ${from}`);
  return source.replace(from, to);
};
const candidates = {
  baseline: engineSource,
  standardNewFloorPlusTwo: replaceOnce(
    engineSource,
    'const heal=s.difficulty==="matinee"?5:4;',
    'const heal=s.difficulty==="matinee"?5:s.difficulty==="standard"?6:4;',
  ),
  premiereStartingTonicPlusOne: replaceOnce(
    engineSource,
    'potions: relaxed ? 3 : difficulty === "premiere" && rules < 3 ? 1 : 2,',
    'potions: relaxed ? 3 : difficulty === "premiere" && rules < 3 ? 1 : difficulty === "premiere" && rules >= 4 ? 3 : 2,',
  ),
  premiereFloorFocusPlusOne: replaceOnce(
    engineSource,
    's.hp=Math.min(s.maxHp,s.hp+heal);grantFocus(s,4);',
    's.hp=Math.min(s.maxHp,s.hp+heal);grantFocus(s,s.difficulty==="premiere"?5:4);',
  ),
};
const seedStart = Number(process.argv[2] || 7101);
const seedCount = Number(process.argv[3] || 30);
const modes = ["matinee", "standard", "premiere"];
const results = {};
for (const [name, source] of Object.entries(candidates)) {
  const modulePath = path.join(temp, `${name}.cjs`);
  fs.writeFileSync(modulePath, source);
  const E = require(modulePath);
  const runs = [];
  for (const difficulty of modes)
    for (let seed = seedStart; seed < seedStart + seedCount; seed++)
      runs.push(simulate(E, { id: "scream", seed, difficulty, style: "tactical", maxTurns: 2400 }));
  results[name] = modes.map((difficulty) => {
    const group = runs.filter((r) => r.difficulty === difficulty);
    return {
      difficulty,
      attempts: group.length,
      wins: group.filter((r) => r.won).length,
      deaths: group.filter((r) => r.ended && !r.won).length,
      stalls: group.filter((r) => !r.ended).length,
      meanFloor: Number((group.reduce((sum, r) => sum + r.floor, 0) / group.length).toFixed(2)),
      meanPotions: Number((group.reduce((sum, r) => sum + r.potions, 0) / group.length).toFixed(2)),
      meanFocus: Number((group.reduce((sum, r) => sum + r.focus, 0) / group.length).toFixed(2)),
    };
  });
}
const report = {
  engineHash: crypto.createHash("sha256").update(engineSource).digest("hex"),
  policyHash: crypto.createHash("sha256").update(fs.readFileSync(policyPath)).digest("hex"),
  seedStart,
  seedCount,
  results,
};
const output = path.join(root, "output/final-cut", `rules4-recovery-scream-${seedStart}.json`);
fs.writeFileSync(output, JSON.stringify(report));
console.log(JSON.stringify({ output, engineHash: report.engineHash, results }));
