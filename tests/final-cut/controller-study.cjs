"use strict";

// Ablate the two player-policy adjustments on the same rules4 seeds.
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const crypto = require("node:crypto");
const root = path.resolve(__dirname, "../..");
const enginePath = path.join(root, "includes/modules/arcade/final-cut/engine.js");
const engineSource = fs.readFileSync(enginePath, "utf8");
const currentPath = path.join(__dirname, "balance.cjs");
const baselinePolicyPath = path.join(root, "output/final-cut/balance-rules4-precontroller.cjs");
const currentPolicy = fs.readFileSync(currentPath, "utf8");
const baselinePolicy = fs.readFileSync(baselinePolicyPath, "utf8");
const finisher = `    // If a basic melee can already finish the adjacent foe, save focus for
    // the next threat. This is especially important for expensive casters.
    if (
      style === "tactical" &&
      e &&
      E.dist(e, s.player) === 1 &&
      e.hp <= E.armorDamage(E.stats(s).atk, e.armor || 0)
    ) {
      perform({ type: "move", dx: e.x - s.player.x, dy: e.y - s.player.y });
      continue;
    }
`;
const anchor = `    if (style === "tactical") {\n      // Scream's melee passive`;
const insertOnce = (source, from, to, label) => {
  if (!source.includes(from)) throw new Error(`Missing source fragment for ${label}`);
  return source.replace(from, to);
};
const noirOnly = insertOnce(currentPolicy, finisher, "", "remove generic finisher");
const finisherOnly = insertOnce(baselinePolicy, anchor, `${finisher}${anchor}`, "add generic finisher");
const variants = { noir_setup_only: noirOnly, melee_finisher_only: finisherOnly };
const temp = fs.mkdtempSync(path.join(os.tmpdir(), "final-cut-controller-study-"));
const seedStart = Number(process.argv[2] || 7101);
const seedCount = Number(process.argv[3] || 30);
const modes = ["matinee", "standard", "premiere"];
const classes = ["stunt", "illusion", "noir", "scream", "director"];
const reports = {};
for (const [name, source] of Object.entries(variants)) {
  const file = path.join(temp, `${name}.cjs`);
  fs.writeFileSync(file, source);
  const { simulate } = require(file);
  const runs = [];
  for (const difficulty of modes)
    for (const id of classes)
      for (let seed = seedStart; seed < seedStart + seedCount; seed++)
        runs.push(simulate(require(enginePath), { id, seed, difficulty, style: "tactical", maxTurns: 2400 }));
  reports[name] = modes.flatMap((difficulty) => classes.map((id) => {
    const g = runs.filter((r) => r.difficulty === difficulty && r.id === id);
    return {
      difficulty,
      class: id,
      attempts: g.length,
      wins: g.filter((r) => r.won).length,
      deaths: g.filter((r) => r.ended && !r.won).length,
      stalls: g.filter((r) => !r.ended).length,
      meanFloor: Number((g.reduce((sum, r) => sum + r.floor, 0) / g.length).toFixed(2)),
    };
  }));
}
const report = {
  engineHash: crypto.createHash("sha256").update(engineSource).digest("hex"),
  seedStart,
  seedCount,
  currentPolicyHash: crypto.createHash("sha256").update(currentPolicy).digest("hex"),
  baselinePolicyHash: crypto.createHash("sha256").update(baselinePolicy).digest("hex"),
  reports,
};
const output = path.join(root, "output/final-cut", `controller-study-${seedStart}.json`);
fs.writeFileSync(output, JSON.stringify(report));
console.log(JSON.stringify({ output, engineHash: report.engineHash, reports }));
