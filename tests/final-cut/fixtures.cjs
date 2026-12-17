// Review-only save files for exercising UI states through the normal Import flow.
const E = require("../../includes/modules/arcade/final-cut/engine.js"),
  fs = require("node:fs"),
  path = require("node:path");
const out = path.resolve(__dirname, "../../output/final-cut");
fs.mkdirSync(out, { recursive: true });
function write(name, s) {
  if (!E.valid(s)) throw Error("Invalid fixture " + name);
  fs.writeFileSync(
    path.join(out, `qa-${name}.json`),
    JSON.stringify({
      version: 1,
      run: s,
      meta: {
        runs: 0,
        bestFloor: s.floor,
        victories: 0,
        stars: 0,
        recorded: [],
      },
      settings: { sound: false },
    }),
  );
}
for (const floor of [5, 10, 15]) {
  const s = E.create("illusion", 71);
  s.floor = floor;
  E.generate(s);
  const e = s.enemies.find((e) => e.boss);
  let p = null;
  for (const [dx, dy] of [
    [-2, 0],
    [2, 0],
    [0, 2],
    [0, -2],
    [-1, 0],
    [1, 0],
  ]) {
    const x = e.x + dx,
      y = e.y + dy;
    if (E.walkable(s, x, y) && !s.enemies.some((v) => v.x === x && v.y === y)) {
      p = { x, y };
      break;
    }
  }
  s.player = { ...p, shield: 0 };
  s.gold = 75;
  s.spells = ["flare", "freeze", "mend", "flash"];
  e.alert = true;
  e.phase = 2;
  E.act(s, { type: "wait" });
  write("boss" + floor, s);
}
const talent = E.create("noir", 82);
talent.xp = talent.nextXp;
E.act(talent, { type: "wait" });
write("talent", talent);
const death = E.create("scream", 83);
death.hp = 0;
death.ended = true;
death.log.push({
  text: "CUT. A silver-screen shade ended this take. Your festival stars survive.",
  type: "danger",
  turn: 0,
});
write("death", death);
const win = E.create("director", 84);
win.floor = 15;
E.generate(win);
win.enemies = [];
const exit = win.objects.find((o) => o.type === "exit");
win.player.x = exit.x;
win.player.y = exit.y;
win.stars = 3;
win.bosses = 3;
E.act(win, { type: "descend" });
write("victory", win);
console.log("6 valid UI review fixtures written.");
