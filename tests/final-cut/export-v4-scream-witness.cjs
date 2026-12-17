"use strict";

// Create a legal rules4 full-run save and live boss checkpoints from a replay.
const fs = require("node:fs");
const path = require("node:path");
const E = require("../../includes/modules/arcade/final-cut/engine.js");
const { simulate } = require("./balance.cjs");
const out = path.resolve(__dirname, "../../output/final-cut");
const classId = process.argv[2] || "scream";
const seed = Number(process.argv[3] || 7102);
const difficulty = process.argv[4] || "standard";
const run = simulate(E, { id: classId, seed, difficulty, style: "tactical", record: true, maxTurns: 2400 });
if (!run.won) throw new Error(`Chosen run did not win: ${classId}/${difficulty}/${seed} floor ${run.floor}`);
const replay = E.create(classId, seed, difficulty);
const checkpoints = new Map();
let fullHpBoss15 = null;
for (let index = 0; index < run.replay.length; index++) {
  const action = run.replay[index];
  const result = E.act(replay, action);
  if (!result.ok || !E.valid(replay)) throw new Error(`Invalid replay action ${index}: ${JSON.stringify(action)}`);
  const visible = E.visible(replay);
  if (!fullHpBoss15 && replay.floor === 15) {
    const boss = replay.enemies.find((enemy) => enemy.boss && visible.has(E.index(replay, enemy.x, enemy.y)) && enemy.hp > 0 && enemy.hp === enemy.maxHp);
    if (boss) fullHpBoss15 = { state: JSON.parse(JSON.stringify(replay)), actionIndex: index, boss: JSON.parse(JSON.stringify(boss)) };
  }
  for (const floor of [10, 15]) {
    if (checkpoints.has(floor) || replay.floor !== floor) continue;
    const boss = replay.enemies.find((enemy) => enemy.boss && visible.has(E.index(replay, enemy.x, enemy.y)) && enemy.hp > 0 && enemy.intent);
    if (boss) checkpoints.set(floor, { state: JSON.parse(JSON.stringify(replay)), actionIndex: index, boss: JSON.parse(JSON.stringify(boss)) });
  }
}
if (!replay.won || !E.valid(replay)) throw new Error("Independent replay did not finish legally");
const score = E.score(replay);
const entry = {
  runId: replay.runId,
  classId: replay.classId,
  difficulty: replay.difficulty,
  score,
  kills: replay.kills,
  turns: replay.turn,
  floor: replay.deepest || replay.floor,
  cleared: replay.sceneResults.length,
  won: replay.won,
};
const profile = {
  version: 1,
  run: replay,
  meta: {
    runs: 1,
    bestFloor: replay.deepest || replay.floor,
    victories: 1,
    stars: replay.stars,
    recorded: [replay.runId],
    records: [entry],
    classStats: {
      [`${classId}:${difficulty}`]: {
        runs: 1,
        wins: 1,
        bestFloor: replay.deepest || replay.floor,
        bestCleared: replay.sceneResults.length,
        bestScore: score,
        fastestWin: replay.turn,
      },
    },
  },
  settings: { sound: false, music: false },
};
if (!E.valid(profile.run)) throw new Error("Full-run state failed engine validation");
fs.mkdirSync(out, { recursive: true });
fs.writeFileSync(path.join(out, "v4-long-profile.json"), JSON.stringify(profile));
for (const [floor, item] of checkpoints) {
  const checkpoint = {
    version: 1,
    run: item.state,
    meta: { runs: 0, bestFloor: floor, victories: 0, stars: 0, recorded: [] },
    settings: { sound: false, music: false },
  };
  fs.writeFileSync(path.join(out, `v4-qa-scream-boss${floor}.json`), JSON.stringify(checkpoint));
  fs.writeFileSync(path.join(out, `v4-qa-scream-boss${floor}-replay.json`), JSON.stringify({
    from: { floor, turn: item.state.turn, boss: item.boss },
    remaining: run.replay.slice(item.actionIndex + 1),
  }));
}
if (fullHpBoss15) {
  const checkpoint = {
    version: 1,
    run: fullHpBoss15.state,
    meta: { runs: 0, bestFloor: 15, victories: 0, stars: 0, recorded: [] },
    settings: { sound: false, music: false },
  };
  fs.writeFileSync(path.join(out, "v4-qa-scream-boss15-fullhp.json"), JSON.stringify(checkpoint));
  fs.writeFileSync(path.join(out, "v4-qa-scream-boss15-fullhp-replay.json"), JSON.stringify({
    from: { floor: 15, turn: fullHpBoss15.state.turn, boss: fullHpBoss15.boss },
    remaining: run.replay.slice(fullHpBoss15.actionIndex + 1),
  }));
}
console.log(JSON.stringify({
  classId, seed, difficulty, score, turns: replay.turn, hp: replay.hp,
  potions: replay.potions, bosses: replay.bosses, cleared: replay.sceneResults.length,
  gear: replay.equip, checkpoints: [...checkpoints].map(([floor, item]) => ({ floor, turn: item.state.turn, hp: item.state.hp, focus: item.state.mp, bossHp: item.boss.hp, intent: item.boss.intent })),
  fullHpBoss15: fullHpBoss15 && { turn: fullHpBoss15.state.turn, hp: fullHpBoss15.state.hp, focus: fullHpBoss15.state.mp, bossHp: fullHpBoss15.boss.hp, bossMaxHp: fullHpBoss15.boss.maxHp, intent: fullHpBoss15.boss.intent },
}, null, 2));
