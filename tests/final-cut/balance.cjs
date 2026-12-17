"use strict";
// A fog-limited player model: route planning uses only explored tiles and visible foes/props.
// This complements, and does not substitute for, hands-on browser playtests.
const fs = require("node:fs");
const path = require("node:path");
function simulate(
  E,
  {
    id = "stunt",
    seed = 1,
    difficulty = "standard",
    style = "tactical",
    maxTurns = 4000,
    record = false,
    backtrack = false,
  } = {},
) {
  const s = E.create(id, seed, difficulty),
    replay = [],
    timeline = [],
    counts = { skills: 0, spells: 0, heals: 0, guards: 0, dodges: 0, melee: 0 };
  let goal = null,
    oldFloor = 0,
    steps = 0,
    loot = 0,
    lastKills = 0,
    blocked = 0,
    lastDodge = -1,
    lastKillTurn = 0;
  const policyTrace = { noGoal: 0, routeMisses: [], shopChoices: 0, backtrackTrips: 0, backtrackBuys: 0, backtrackEvents: [] };
  const knownShops = new Map();
  const knownUpstairs = new Map();
  const retreatTried = new Set();
  let retreat = null;
  const directions = [
    [0, -1],
    [1, 0],
    [0, 1],
    [-1, 0],
  ];
  const key = (p) => p.y * s.w + p.x;
  const spellCost = (name) =>
    E.castCost ? E.castCost(s, "spell", name) : E.SPELLS[name].cost;
  const visits = new Map([[key(s.player), 1]]);
  const recentPositions = [];
  function gearScore(item) {
    const matches = {
      stunt: { breakaway: 6, stunt: 5, rhythm: 4 },
      illusion: {
        arc: 6,
        quickchange: 4,
        ghostlight: 5,
        moonstone: 5,
        ricochet: 4,
      },
      noir: { ricochet: 5, mirror: 5, rhythm: 4, trench: 4 },
      scream: { echo: 6, directors: 6, ghostlight: 4, rhythm: 4 },
      director: { echo: 6, directors: 6, quickchange: 4, rhythm: 5 },
    };
    return item.power * 2 + (matches[id]?.[item.effect] || 0);
  }
  function shopChoice(shop) {
    if (!E.shopOffers || !E.current?.(s) || !shop) return null;
    if (s.enemies.some((e) => e.alert && E.dist(e, s.player) < 8)) return null;
    const offers = E.shopOffers(s, shop);
    const offer = (key) => offers.find((o) => o.id === key && !o.sold && s.gold >= o.price);
    if (
      s.hp <= s.maxHp - 14 &&
      (s.hp < s.maxHp * 0.82 || s.mp < s.maxMp * 0.65) &&
      offer("meal")
    ) return "meal";
    if (s.mp <= s.maxMp - 5 && offer("soda")) return "soda";
    if (s.potions === 0 && offer("tonic")) return "tonic";
    const prop = offer("prop");
    if (
      prop &&
      prop.item &&
      gearScore(prop.item) >= gearScore(s.equip[prop.item.slot]) + 4 &&
      s.gold >= prop.price + 24
    ) return "prop";
    return null;
  }
  function talentChoice() {
    if (style === "mash")
      return s.talents.vitality < 2
        ? "vitality"
        : s.talents.power < 3
          ? "power"
          : "arcana";
    if (s.talents.vitality < (id === "stunt" ? 1 : 2)) return "vitality";
    if (["illusion", "director", "scream"].includes(id))
      return s.talents.arcana < 4
        ? "arcana"
        : s.talents.power < 2
          ? "power"
          : "vitality";
    if (id === "noir")
      return s.talents.arcana < 3
        ? "arcana"
        : s.talents.power < 3
          ? "power"
          : "vitality";
    return s.talents.power < 5
      ? "power"
      : s.talents.arcana < 2
        ? "arcana"
        : "vitality";
  }
  function routes() {
    const q = [{ ...s.player, first: null, steps: 0 }],
      map = new Map([[key(s.player), q[0]]]);
    for (let i = 0; i < q.length; i++) {
      const p = q[i];
      for (const [dx, dy] of directions) {
        const x = p.x + dx,
          y = p.y + dy,
          k = y * s.w + x;
        if (
          x < 0 ||
          y < 0 ||
          x >= s.w ||
          y >= s.h ||
          map.has(k) ||
          !s.seen[k] ||
          s.grid[k] !== 1
        )
          continue;
        const next = { x, y, first: p.first || { x, y }, steps: p.steps + 1 };
        map.set(k, next);
        q.push(next);
      }
    }
    return map;
  }
  function perform(a) {
    const before = s.turn,
      beforePlayer = key(s.player),
      kills = s.kills,
      result = E.act(s, a);
    if (result.ok) {
      if (record) {
        if (!E.valid(s)) throw new Error(`Invalid state after ${id} ${a.type}`);
        replay.push(JSON.parse(JSON.stringify(a)));
      }
      if (a.type === "skill") counts.skills++;
      if (a.type === "spell") counts.spells++;
      if (a.type === "potion") counts.heals++;
      if (a.type === "wait") counts.guards++;
      if (a.type === "choose" && a.choice === "equip") loot++;
      if (
        a.type === "move" &&
        s.player.x + a.dx !== s.player.x &&
        s.kills > kills
      )
        counts.melee++;
      if (s.kills > kills) {
        lastKills = s.kills;
        lastKillTurn = s.turn;
        goal = null;
      }
      if (a.type === "move") {
        const position = key(s.player);
        visits.set(position, (visits.get(position) || 0) + 1);
        if (position !== beforePlayer) {
          recentPositions.push(position);
          if (recentPositions.length > 6) recentPositions.shift();
        }
      }
      blocked = 0;
    } else blocked++;
    return result.ok && s.turn !== before;
  }
  function shortMovementCycle() {
    for (let period = 1; period <= 3; period++) {
      if (recentPositions.length < period * 2) continue;
      const tail = recentPositions.slice(-period * 2);
      if (tail.slice(0, period).every((position, i) => position === tail[i + period]))
        return true;
    }
    return false;
  }
  while (
    !s.ended &&
    s.turn < maxTurns &&
    steps++ < maxTurns * 2 &&
    blocked < 8
  ) {
    if (s.floor !== oldFloor) {
      timeline.push({
        floor: s.floor,
        turn: s.turn,
        hp: s.hp,
        maxHp: s.maxHp,
        potions: s.potions,
        atk: E.stats(s).atk,
        armor: E.stats(s).def,
      });
      oldFloor = s.floor;
      goal = null;
      loot = 0;
    }
    if(s.pending?.type==="loot" && (s.inventory||[]).length>=E.INVENTORY_LIMIT){
      const worst=s.inventory.reduce((best,item,i)=>gearScore(item)<gearScore(s.inventory[best])?i:best,0);
      perform({type:"dropItem",index:worst});continue;
    }
    if (s.pending) {
      perform({
        type: "choose",
        choice:
          s.pending.type === "talent"
            ? talentChoice()
            : (
                  style === "tactical"
                    ? gearScore(s.pending.item) >
                      gearScore(s.equip[s.pending.item.slot])
                    : s.pending.item.power > s.equip[s.pending.item.slot].power
                )
              ? "equip"
              : "leave",
      });
      continue;
    }
    // v0.14 dropped equipment is retrieved with an explicit pickup action.
    // Older controller treated every object underfoot as a wait-to-interact tile.
    const groundGear = s.objects.find((o) => o.type === "equipment" && key(o) === key(s.player));
    if (groundGear && gearScore(groundGear.item) > gearScore(s.equip[groundGear.item.slot])) {
      perform({ type: "pickup" });
      continue;
    }
    const view = E.visible(s),
      map = routes(),
      foes = s.enemies
        .filter((e) => view.has(key(e)))
        .sort(
          (a, b) =>
            (map.get(key(a))?.steps ?? 999) - (map.get(key(b))?.steps ?? 999),
        );
    // The UI draws a telegraph when its tile is visible, even if its source
    // enemy is hidden by a wall. Keep targeting restricted to `foes`, but use
    // the same visible-tile rule as draw() for danger avoidance.
    const visibleTelegraphs = s.enemies.filter((enemy) =>
      enemy.intent?.tiles.some((p) => view.has(key(p))),
    );
    const threatensVisibleTile = (p) => s.enemies.some((enemy) =>
      enemy.intent?.tiles.some((t) => key(t) === key(p) && view.has(key(t))),
    );
    if (backtrack) {
      const observedShop = s.objects.find(
        (o) => o.type === "concession" && view.has(key(o)),
      );
      if (observedShop)
        knownShops.set(s.floor, JSON.parse(JSON.stringify(observedShop)));
      const observedUpstairs = s.objects.find(
        (o) => o.type === "upstairs" && view.has(key(o)),
      );
      if (observedUpstairs)
        knownUpstairs.set(s.floor, JSON.parse(JSON.stringify(observedUpstairs)));
    }
    const threats = visibleTelegraphs.filter((e) =>
      e.intent?.tiles.some((p) => key(p) === key(s.player) && view.has(key(p))),
    );
    const immediateThreats = threats.filter((e) => !(e.intent.delay > 0));
    const exposedArmor = Math.max(0, E.stats(s).def - (s.exposed > s.turn ? 2 : 0));
    const markedDamage = immediateThreats.reduce((total, e) => {
      const toxicGround = e.intent.label?.startsWith("TOXIC GROUND");
      const blows = e.tempo === "duelist" ? 2 : 1;
      let damage = 0;
      for (let n = 0; n < blows; n++) {
        const raw = toxicGround
          ? Math.ceil(e.atk * 0.4)
          : blows === 2
            ? Math.ceil(e.atk * 0.65)
            : e.atk;
        let hit = E.armorDamage(raw, exposedArmor);
        if (s.difficulty === "matinee") hit = Math.max(1, hit - 1);
        if (e.range > 1 && Object.values(s.equip).some((item) => item.effect === "velvet"))
          hit = Math.max(1, hit - 2);
        damage += hit;
      }
      return total + damage;
    }, 0);
    const incomingDamage = Math.max(0, markedDamage - s.player.shield);
    // Suppress evasion only during a short repeated movement cycle. Total
    // visits to a tile no longer disable dodges for the rest of a scene.
    const dodgeLoop = shortMovementCycle();
    if (
      style === "tactical" &&
      !dodgeLoop &&
      threats.some((e) => e.intent?.delay === 1) &&
      lastDodge !== s.turn &&
      !foes.some((e) => E.dist(e, s.player) === 1 && e.hp <= E.stats(s).atk)
    ) {
      const destinations = [...map.values()]
        .filter(
          (p) =>
            p.steps > 0 &&
            p.steps <= 2 &&
            !foes.some((e) => key(e) === key(p)) &&
            !threatensVisibleTile(p) &&
            !threatensVisibleTile(p.first),
        )
        .sort((a, b) => a.steps - b.steps);
      if (destinations.length) {
        const p = destinations[0].first;
        perform({ type: "move", dx: p.x - s.player.x, dy: p.y - s.player.y });
        counts.dodges++;
        lastDodge = s.turn;
        goal = null;
        continue;
      }
    }
    if (
      style === "tactical" &&
      !dodgeLoop &&
      threats.length &&
      lastDodge !== s.turn &&
      s.turn - lastKillTurn < 2 &&
      !foes.some(
        (e) =>
          E.dist(e, s.player) === 1 &&
          (e.hp <= E.stats(s).atk ||
            e.range > 1 ||
            e.kind === "ghoul" ||
            e.boss),
      )
    ) {
      const safe = directions
        .map(([dx, dy]) => ({ dx, dy, x: s.player.x + dx, y: s.player.y + dy }))
        .filter(
          (p) =>
            map.has(key(p)) &&
            !foes.some((e) => key(e) === key(p)) &&
            !threatensVisibleTile(p),
        );
      if (safe.length) {
        const p = safe.sort(
          (a, b) =>
            Math.min(...threats.map((e) => E.dist(a, e))) -
            Math.min(...threats.map((e) => E.dist(b, e))),
        )[0];
        perform({ type: "move", dx: p.dx, dy: p.dy });
        counts.dodges++;
        lastDodge = s.turn;
        goal = null;
        continue;
      }
    }
    if (s.potions && s.hp <= Math.max(s.maxHp * 0.38, incomingDamage)) {
      perform({ type: "potion" });
      continue;
    }
    // A visible enemy can still be outside the explored, walkable route graph.
    // Keep ranged attacks eligible, but never let an unreachable foe pin movement.
    const reachableFoes = foes.filter((v) => map.has(key(v)));
    const e = foes[0];
    const routeEnemy = reachableFoes[0];
    const canSee = (v, range) =>
      !!v && E.dist(v, s.player) <= range && E.line(s, s.player, v) && view.has(key(v));
    const safeStep = (target, requireSight = false) => {
      const candidates = directions
        .map(([dx, dy]) => ({ dx, dy, x: s.player.x + dx, y: s.player.y + dy }))
        .filter(
          (p) =>
            map.has(key(p)) &&
            !foes.some((v) => key(v) === key(p)) &&
            !threatensVisibleTile(p) &&
            (!requireSight || canSee({ ...target, x: p.x, y: p.y }, 7)),
        );
      candidates.sort(
        (a, b) =>
          E.dist(a, target) - E.dist(b, target) ||
          E.dist(b, s.player) - E.dist(a, s.player),
      );
      return candidates[0] || null;
    };
    if (style === "tactical" && id === "scream") {
      const followup = foes.find((v) => v.stun > 0 && E.dist(v, s.player) === 1);
      if (followup) {
        perform({ type: "move", dx: followup.x - s.player.x, dy: followup.y - s.player.y });
        continue;
      }
    }
    if (style === "tactical" && id === "director") {
      const followup = foes.find((v) => v.stun > 0 && E.dist(v, s.player) === 1);
      if (followup) {
        perform({ type: "move", dx: followup.x - s.player.x, dy: followup.y - s.player.y });
        continue;
      }
    }
    // If a basic melee can already finish the adjacent foe, save focus for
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
    if (
      style === "tactical" &&
      lastDodge === s.turn &&
      e &&
      E.dist(e, s.player) === 2 &&
      !e.intent &&
      e.range === 1
    ) {
      lastDodge = -1;
      perform({ type: "wait" });
      continue;
    }
    if (style === "tactical") {
      if (
        s.spells.includes("mend") &&
        s.hp < s.maxHp * 0.5 &&
        s.mp >= spellCost("mend")
      ) {
        perform({ type: "spell", spell: "mend" });
        continue;
      }
      if (e) {
        const c = E.CLASSES.find((c) => c.id === id),
          d = E.dist(e, s.player);
        let ability = false;
        if (s.mp >= E.castCost(s, "skill")) {
          if (id === "noir" && d <= 7 && E.line(s, s.player, e))
            ability = true;
          // Illusion gains +3 magic by alternating skill/spell. When the last
          // cast was a skill, leave the skill unused so a bonus spell can fire.
          if (
            id === "illusion" &&
            s.lastCast !== "skill" &&
            d <= 6 &&
            E.line(s, s.player, e)
          ) ability = true;
          if (id === "stunt" && d === 1 && !s.primed) ability = true;
          if (id === "scream") {
            const inRange = foes.filter((v) => canSee(v, 4));
            const fresh = inRange.some((v) => !v.stun);
            const danger = inRange.some((v) =>
              v.intent?.tiles.some((p) => key(p) === key(s.player)),
            );
            // An ordinary stun lasts three turns including the cast, so at
            // distance two one step can still land a melee follow-up. Use an
            // early cast to interrupt an attack already aimed at the hero.
            ability = fresh && (danger || d <= 2) &&
              !(e.boss && e.stunWard) &&
              !inRange.some((v) => v.boss && v.stunWard);
          }
          if (
            id === "director" && d <= 3 && !e.stun &&
            !(e.boss && e.stunWard) &&
            !foes.some((v) => v.boss && v.stunWard && canSee(v, 5))
          ) ability = true;
        }
        if (id === "noir" && canSee(e, 7)) {
          const setupState = { ...s, lastAction: "step" };
          const minimumFocus = E.castCost(setupState, "skill");
          const skillDamage = 15 + E.stats(s).magic;
          const primedDamage = skillDamage + 4;
          const savesAttack =
            Math.ceil(e.hp / primedDamage) <
            Math.ceil(e.hp / E.armorDamage(skillDamage, e.armor || 0));
          const baseShotKills =
            e.hp <= E.armorDamage(skillDamage, e.armor || 0);
          if (
            s.mp >= minimumFocus &&
            s.lastAction !== "step" &&
            (savesAttack || s.lastAction === "skill" || s.mp < E.castCost(s, "skill")) &&
            !baseShotKills &&
            d > 1 &&
            !threats.length
          ) {
            const p = safeStep(e, true);
            if (p) {
              perform({ type: "move", dx: p.dx, dy: p.dy });
              goal = null;
              continue;
            }
          }
          if (s.lastAction === "step" && s.mp >= E.castCost(s, "skill"))
            ability = true;
        }
        if (
          id === "illusion" &&
          s.lastCast === "skill" &&
          s.spells.includes("flare") &&
          s.mp >= spellCost("flare") &&
          d <= E.SPELLS.flare.range &&
          E.line(s, s.player, e) &&
          perform({ type: "spell", spell: "flare", target: e.id })
        ) continue;
        if (
          id === "illusion" &&
          s.lastCast === "skill" &&
          !s.spells.includes("flare") &&
          s.spells.includes("freeze") &&
          !e.stun &&
          s.mp >= spellCost("freeze") &&
          d <= E.SPELLS.freeze.range &&
          E.line(s, s.player, e) &&
          perform({ type: "spell", spell: "freeze", target: e.id })
        ) continue;
        if (ability && perform({ type: "skill", target: e.id })) continue;
        if (
          !(id === "scream" && e.stun > 0) &&
          !(e.boss && e.stunWard) &&
          s.spells.includes("freeze") &&
          !e.stun &&
          s.mp >= spellCost("freeze") &&
          d <= 5 &&
          E.line(s, s.player, e) &&
          perform({ type: "spell", spell: "freeze", target: e.id })
        )
          continue;
        if (
          !(id === "scream" && e.stun > 0) &&
          s.spells.includes("flare") &&
          d <= 6 &&
          s.mp >= spellCost("flare") &&
          E.line(s, s.player, e) &&
          perform({ type: "spell", spell: "flare", target: e.id })
        )
          continue;
      }
    }
    if (routeEnemy && (E.dist(routeEnemy, s.player) <= 3 || routeEnemy.alert))
      goal = { ...routeEnemy, type: "enemy", id: routeEnemy.id };
    if (goal?.type === "enemy") {
      const current = foes.find((e) => e.id === goal.id);
      goal = current && map.has(key(current))
        ? { ...current, type: "enemy", id: current.id }
        : s.seen[key(goal)] && map.has(key(goal))
          ? goal
          : null;
    }
    if (goal && key(goal) === key(s.player)) goal = null;
    const known = s.objects.filter(
      (o) =>
        s.seen[key(o)] &&
        (o.type === "exit" || view.has(key(o))) &&
        map.has(key(o)),
    );
    const currentShop = known.find(
      (o) => o.type === "concession" && key(o) === key(s.player),
    );
    const purchase = currentShop && shopChoice(currentShop);
    if (purchase) {
      policyTrace.shopChoices++;
      perform({ type: "buy", choice: purchase });
      if (backtrack) knownShops.set(s.floor, JSON.parse(JSON.stringify(currentShop)));
      if (retreat?.phase === "shop" && s.floor === retreat.shopFloor) {
        policyTrace.backtrackBuys++;
        policyTrace.backtrackEvents.push({ type: "bought", floor: s.floor, choice: purchase });
        retreat.phase = "return";
      }
      continue;
    }
    if (retreat?.phase === "shop" && s.floor === retreat.shopFloor && currentShop) {
      policyTrace.backtrackEvents.push({ type: "no-buy", floor: s.floor });
      retreat.phase = "return";
    }
    if (backtrack && !retreat && s.floor > 1) {
      const safe = !foes.some((v) => v.alert && E.dist(v, s.player) < 8);
      const previousShop = knownShops.get(s.floor - 1);
      const choice = previousShop && shopChoice(previousShop);
      const stairs = knownUpstairs.get(s.floor);
      const visitKey = `${s.floor}:${s.floor - 1}`;
      if (
        safe &&
        choice &&
        choice !== "prop" &&
        (s.hp < s.maxHp * 0.42 || s.mp < s.maxMp * 0.4) &&
        stairs &&
        !retreatTried.has(visitKey)
      ) {
        retreat = {
          fromFloor: s.floor,
          shopFloor: s.floor - 1,
          phase: "up",
          choice,
        };
        retreatTried.add(visitKey);
        policyTrace.backtrackTrips++;
        policyTrace.backtrackEvents.push({ type: "start", from: s.floor, to: s.floor - 1, choice, stairs: { x: stairs.x, y: stairs.y }, shop: { x: previousShop.x, y: previousShop.y } });
        goal = null;
      }
    }
    if (known.some((o) => !["exit", "upstairs", "concession", "equipment"].includes(o.type) && key(o) === key(s.player))) {
      perform({ type: "wait" });
      goal = null;
      continue;
    }
    const bossRequired =
      s.floor % 5 === 0 && s.bosses < Math.floor(s.floor / 5);
    if (!goal) {
      const useful = known
        .filter(
          (o) =>
            o.type !== "exit" &&
            o.type !== "upstairs" &&
            o.type !== "equipment" &&
            (o.type !== "concession" || !!shopChoice(o)) &&
            (o.type !== "fountain" ||
              s.hp < s.maxHp * 0.85 ||
              s.mp < s.maxMp * 0.6),
        )
        .sort((a, b) => map.get(key(a)).steps - map.get(key(b)).steps);
      const exit = known.find((o) => o.type === "exit");
      if (useful.length) goal = { ...useful[0] };
      else if (exit && key(exit) !== key(s.player)) goal = { ...exit };
      else {
        const frontier = [...map.values()]
          .filter(
            (p) =>
              p.steps > 0 &&
              directions.some(([dx, dy]) => {
                const x = p.x + dx,
                  y = p.y + dy;
                return (
                  x >= 0 && y >= 0 && x < s.w && y < s.h && !s.seen[y * s.w + x]
                );
              }),
          )
          .sort((a, b) => a.steps - b.steps);
        if (exit && bossRequired) {
          const scouts = [...map.values()]
            .filter((p) => p.steps > 0 && E.dist(p, exit) <= 4)
            .sort(
              (a, b) =>
                (visits.get(key(a)) || 0) - (visits.get(key(b)) || 0) ||
                E.dist(a, exit) - E.dist(b, exit) ||
                a.steps - b.steps,
            );
          if (scouts.length) goal = { ...scouts[0], type: "boss-search" };
          else if (frontier.length) goal = { ...frontier[0], type: "frontier" };
          else policyTrace.noGoal++;
        } else if (frontier.length) goal = { ...frontier[0], type: "frontier" };
        else if (exit && !bossRequired) goal = { ...exit };
        else policyTrace.noGoal++;
      }
    }
    if (!goal) {
      blocked++;
      perform({ type: "wait" });
      if (blocked > 6) break;
      continue;
    }
    if (retreat) {
      const safe = !foes.some((v) => v.alert && E.dist(v, s.player) < 8);
      if (safe) {
        let target = null;
        if (retreat.phase === "up" && s.floor === retreat.fromFloor)
          target = knownUpstairs.get(s.floor);
        else if (retreat.phase === "shop" && s.floor === retreat.shopFloor)
          target = knownShops.get(s.floor);
        else if (retreat.phase === "return" && s.floor === retreat.shopFloor)
          target = known.find((o) => o.type === "exit");
        if (target && map.has(key(target)))
          goal = { ...target, type: retreat.phase === "up" ? "upstairs" : retreat.phase === "return" ? "exit" : "concession" };
        else if (policyTrace.backtrackEvents.length < 30)
          policyTrace.backtrackEvents.push({ type: "target-unreachable", phase: retreat.phase, floor: s.floor, target: target && { x: target.x, y: target.y }, mapHas: !!target && map.has(key(target)) });
      }
    }
      if (goal.type === "exit" && key(goal) === key(s.player) && !bossRequired) {
      if (retreat?.phase === "return" && s.floor === retreat.shopFloor) {
        perform({ type: "descend" });
        policyTrace.backtrackEvents.push({ type: "returned", floor: s.floor });
        retreat = null;
        goal = null;
        continue;
      }
      perform({ type: "descend" });
      goal = null;
      continue;
    }
    if (goal.type === "upstairs" && key(goal) === key(s.player) && retreat?.phase === "up") {
      perform({ type: "ascend" });
      policyTrace.backtrackEvents.push({ type: "ascended", floor: s.floor });
      retreat.phase = "shop";
      goal = null;
      continue;
    }
    // The exit may be at the hero after the previous movement; its location is visible.
    if (
      s.objects.some((o) => o.type === "exit" && key(o) === key(s.player)) &&
      !bossRequired &&
      !foes.length &&
      !retreat
    ) {
      perform({ type: "descend" });
      goal = null;
      continue;
    }
    let step = map.get(key(goal))?.first;
    if (dodgeLoop && goal.type === "enemy") {
      const progress = directions
        .map(([dx, dy]) => ({ x: s.player.x + dx, y: s.player.y + dy }))
        .filter((p) => map.has(key(p)) && !s.enemies.some((v) => key(v) === key(p)))
        .sort(
          (a, b) =>
            E.dist(a, goal) - E.dist(b, goal) ||
            (visits.get(key(a)) || 0) - (visits.get(key(b)) || 0),
        );
      if (progress.length && E.dist(progress[0], goal) < E.dist(s.player, goal))
        step = progress[0];
    }
    if (!step) {
      if (policyTrace.routeMisses.length < 30) policyTrace.routeMisses.push({
        type: goal.type || "unknown",
        x: goal.x,
        y: goal.y,
        player: { ...s.player },
        mapHas: map.has(key(goal)),
      });
      goal = null;
      continue;
    }
    // Do not path into a telegraphed tile while routing around a visible foe.
    // The old controller only checked dodges from the tile already threatened.
    if (style === "tactical") {
      const destination = step;
      const occupied = foes.some((v) => key(v) === key(destination));
      const threatened = threatensVisibleTile(destination);
      if (!occupied && threatened) {
        const safe = directions
          .map(([dx, dy]) => ({ x: s.player.x + dx, y: s.player.y + dy, dx, dy }))
          .filter((p) => map.has(key(p)) && !foes.some((v) => key(v) === key(p)) &&
            !threatensVisibleTile(p))
          .sort((a, b) => E.dist(a, goal) - E.dist(b, goal));
        if (safe.length) step = safe[0];
      }
    }
    perform({ type: "move", dx: step.x - s.player.x, dy: step.y - s.player.y });
    if (s.kills !== lastKills) {
      goal = null;
      lastKills = s.kills;
      lastKillTurn = s.turn;
    }
  }
  return {
    id,
    seed,
    difficulty,
    style,
    floor: s.floor,
    won: s.won,
    ended: s.ended,
    turns: s.turn,
    steps,
    hp: s.hp,
    potions: s.potions,
    level: s.level,
    bosses: s.bosses,
    ...(record ? { replay } : {}),
    equipment: s.equip,
    talents: s.talents,
    focus: s.mp,
    ...counts,
    timeline,
    debug: {
      goal,
      blocked,
        policyTrace,
      player: s.player,
      objects: s.objects,
      pending: s.pending,
      remaining: s.enemies.length,
      log: s.log.slice(-3),
    },
  };
}
function summary(runs) {
  const vals = runs.map((r) => r.floor).sort((a, b) => a - b);
  return {
    runs: runs.length,
    wins: runs.filter((r) => r.won).length,
    reach5: runs.filter((r) => r.floor >= 5).length,
    reach8: runs.filter((r) => r.floor >= 8).length,
    medianFloor: vals[Math.floor(vals.length / 2)],
    meanFloor: Number(
      (vals.reduce((a, b) => a + b, 0) / vals.length).toFixed(2),
    ),
    stalled: runs.filter((r) => !r.ended).length,
    meanTurns: Math.round(runs.reduce((a, r) => a + r.turns, 0) / runs.length),
  };
}
module.exports = { simulate, summary };
if (require.main === module) {
  const target =
      process.argv[2] || "../../includes/modules/arcade/final-cut/engine.js",
    E = require(path.resolve(__dirname, target)),
    runs = [];
  for (const style of ["mash", "tactical"])
    for (const id of ["stunt", "illusion", "noir", "scream", "director"])
      for (let n = 1; n <= 4; n++)
        runs.push(simulate(E, { id, seed: 900 + n, style }));
  const result = {
    engine: target,
    groups: ["mash", "tactical"].map((style) => ({
      style,
      ...summary(runs.filter((r) => r.style === style)),
    })),
    runs,
  };
  fs.mkdirSync(path.resolve(__dirname, "../../output/final-cut"), {
    recursive: true,
  });
  fs.writeFileSync(
    path.resolve(
      __dirname,
      `../../output/final-cut/balance-${target.includes("baseline") ? "baseline" : "candidate"}.json`,
    ),
    JSON.stringify(result, null, 2),
  );
  console.log(JSON.stringify(result.groups, null, 2));
}
