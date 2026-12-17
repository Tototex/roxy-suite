"use strict";

// Validate one full legal replay for every class/mode against the final rules4 matrix.
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const E = require("../../includes/modules/arcade/final-cut/engine.js");
const { simulate } = require("./balance.cjs");
const root = path.resolve(__dirname, "../..");
const matrices = [7101, 7201].map((start) => require(path.join(root, `output/final-cut/matrix-rules4-final-${start}.json`)));
assert.equal(new Set(matrices.map((m) => m.engineHash)).size, 1, "matrix engine hashes match");
const classes = E.CLASSES.map((c) => c.id);
const modes = ["matinee", "standard", "premiere"];
const witnesses = [];
let legalActions = 0;
for (const difficulty of modes) {
  for (const classId of classes) {
    const found = matrices
      .flatMap((m) => m.outcomes)
      .find((r) => r.class === classId && r.difficulty === difficulty && r.outcome === "win");
    assert.ok(found, `found winning seed for ${classId}/${difficulty}`);
    const run = simulate(E, { id: classId, seed: found.seed, difficulty, style: "tactical", record: true, maxTurns: 2400 });
    assert.ok(run.won && run.ended && run.bosses === 3, `${classId}/${difficulty}/${found.seed} wins`);
    const replay = E.create(classId, found.seed, difficulty);
    for (const action of run.replay) {
      assert.ok(E.act(replay, action).ok, `legal action ${classId}/${difficulty}/${found.seed}`);
      assert.ok(E.valid(replay), `valid state after action ${classId}/${difficulty}/${found.seed}`);
      legalActions++;
    }
    assert.ok(replay.won && replay.ended && replay.bosses === 3, "independent full replay wins");
    assert.equal(replay.sceneResults.length, 15);
    assert.equal(replay.sceneResults.reduce((n, r) => n + r.turns, 0), replay.turn);
    assert.equal(replay.sceneResults.reduce((n, r) => n + r.kills, 0), replay.kills);
    witnesses.push({
      class: classId,
      difficulty,
      seed: found.seed,
      turns: replay.turn,
      hp: replay.hp,
      potions: replay.potions,
      score: E.score(replay),
      kills: replay.kills,
      bosses: replay.bosses,
      gear: replay.equip,
    });
  }
}
const report = {
  engineHash: crypto.createHash("sha256").update(fs.readFileSync(require.resolve("../../includes/modules/arcade/final-cut/engine.js"))).digest("hex"),
  policyHash: crypto.createHash("sha256").update(fs.readFileSync(path.join(__dirname, "balance.cjs"))).digest("hex"),
  matrixSeeds: [[7101, 30], [7201, 30]],
  witnesses,
  legalReplayActions: legalActions,
};
const out = path.join(root, "output/final-cut", "class-completion-witnesses-v04.json");
fs.writeFileSync(out, JSON.stringify(report));
console.log(JSON.stringify({ out, engineHash: report.engineHash, witnesses: witnesses.length, legalReplayActions: legalActions, classes: witnesses.map(({ gear, ...w }) => w) }, null, 2));
