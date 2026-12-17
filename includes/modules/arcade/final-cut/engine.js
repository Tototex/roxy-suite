/* Final Cut — original, deterministic turn-based simulation. No browser dependencies. */
(function (root) {
  "use strict";
  const W = 35,
    H = 25,
    VERSION = 1;
  const CLASSES = [
    {
      id: "stunt",
      name: "Stunt Double",
      role: "THE SURVIVOR",
      color: "#e9b35c",
      hp: 48,
      mp: 12,
      atk: 7,
      def: 2,
      skill: "Second Take",
      cost: 4,
      description:
        "Hit every adjacent enemy and gain 8 shield. Built to take the fall.",
      weapon: "Breakaway bat",
      spell: "flash",
    },
    {
      id: "illusion",
      name: "Illusionist",
      role: "THE SPELLCASTER",
      color: "#b39afb",
      hp: 34,
      mp: 22,
      atk: 5,
      def: 1,
      skill: "Practical Magic",
      cost: 4,
      description:
        "A piercing spell hits your chosen target for 18 damage. Range 6.",
      weapon: "Prism wand",
      spell: "flare",
    },
    {
      id: "noir",
      name: "Noir Detective",
      role: "THE SHARPSHOOTER",
      color: "#7dbeca",
      hp: 39,
      mp: 16,
      atk: 6,
      def: 1,
      skill: "Deadeye",
      cost: 4,
      description: "A precise 15-damage shot at a chosen enemy. Range 7.",
      weapon: "Silver prop revolver",
      spell: "freeze",
    },
    {
      id: "scream",
      name: "Scream Queen",
      role: "THE CONTROLLER",
      color: "#ec8fa7",
      hp: 38,
      mp: 18,
      atk: 6,
      def: 1,
      skill: "Final Girl",
      cost: 5,
      description: "Your scream damages and stuns all enemies within 4 tiles.",
      weapon: "Silver hairpin",
      spell: "mend",
    },
    {
      id: "director",
      name: "Director",
      role: "THE TACTICIAN",
      color: "#9ec990",
      hp: 40,
      mp: 18,
      atk: 6,
      def: 1,
      skill: "Cut! Reset!",
      cost: 5,
      description: "Freeze nearby enemies for 2 turns and restore 8 health.",
      weapon: "Clapperboard",
      spell: "flare",
    },
  ];
  const SPELLS = {
    flare: {
      name: "Limelight",
      cost: 4,
      description: "14 damage to a target within 6 tiles.",
      range: 6,
    },
    freeze: {
      name: "Freeze Frame",
      cost: 4,
      description: "7 damage and 3 turns of stun. Range 5.",
      range: 5,
    },
    mend: {
      name: "Movie Magic",
      cost: 5,
      description: "Restore 18 health. No target needed.",
    },
    flash: {
      name: "Flashbulb",
      cost: 4,
      description: "9 damage and 2 turns of stun to enemies within 3 tiles.",
    },
  };
  const BIOMES = [
    {
      name: "The Noir Backlot",
      subtitle: "Every shadow has a speaking part.",
      boss: "The Censor",
      enemy: ["paparazzi", "shade", "rat"],
    },
    {
      name: "Monster Studios",
      subtitle: "The practical effects are getting hungry.",
      boss: "The Practical Horror",
      enemy: ["ghoul", "slime", "paparazzi"],
    },
    {
      name: "The Last Premiere",
      subtitle: "One final show. An audience of ghosts.",
      boss: "The Executive Producer",
      enemy: ["shade", "ghoul", "sentinel"],
    },
  ];
  const ENEMIES = {
    paparazzi: { name: "Paparazzo", hp: 13, atk: 5, range: 4, xp: 7 },
    shade: { name: "Silver-screen shade", hp: 16, atk: 6, range: 1, xp: 9 },
    rat: { name: "Popcorn gremlin", hp: 10, atk: 4, range: 1, xp: 6 },
    ghoul: { name: "Stunt ghoul", hp: 22, atk: 8, range: 1, xp: 11 },
    slime: { name: "Celluloid ooze", hp: 19, atk: 7, range: 1, xp: 10 },
    sentinel: { name: "Velvet sentinel", hp: 25, atk: 9, range: 2, xp: 13 },
  };
  const PASSIVES = {
    stunt: {
      name: "Comeback",
      text: "Second Take primes your next melee hit for +4 damage.",
    },
    illusion: {
      name: "Spellweaver",
      text: "Alternate spells and Practical Magic for +3 damage.",
    },
    noir: {
      name: "Hit Your Mark",
      text: "Deadeye deals +4 damage after you move a tile.",
    },
    scream: {
      name: "Final Blow",
      text: "Your melee attacks deal +4 damage to stunned enemies.",
    },
    director: {
      name: "Perfect Timing",
      text: "Damaging a stunned enemy restores 1 focus, once per action.",
    },
  };
  const ITEMS = [
    {
      effect: "breakaway",
      slot: "weapon",
      name: "Breakaway Maul",
      text: "+3 melee damage while you have a shield.",
      synergy: "Stunt Double · Second Take",
    },
    {
      effect: "echo",
      slot: "weapon",
      name: "Echo Microphone",
      text: "+4 melee damage against stunned enemies.",
      synergy: "Scream Queen / Director · crowd control",
    },
    {
      effect: "arc",
      slot: "weapon",
      name: "Arc-light Staff",
      text: "+3 damage with learned spells.",
      synergy: "Illusionist · alternating spells",
    },
    {
      effect: "ricochet",
      slot: "weapon",
      name: "Ricochet Revolver",
      text: "Deadeye (Noir) or Practical Magic (Illusionist) hits one extra foe within 2 tiles of the target for 6 damage.",
      synergy: "Noir Detective / Illusionist · ranged skills",
    },
    {
      effect: "blood",
      slot: "weapon",
      name: "Vampire Prop Blade",
      text: "A melee kill restores 2 health, once per action.",
      synergy: "Melee builds · finish wounded foes",
    },
    {
      effect: "stunt",
      slot: "wardrobe",
      name: "Crash-pad Vest",
      text: "Using a class skill grants at least 3 shield.",
      synergy: "Stunt Double · shielded melee",
    },
    {
      effect: "trench",
      slot: "wardrobe",
      name: "Noir Trench Coat",
      text: "Reduce the first incoming hit of each scene by 6.",
      synergy: "Noir Detective · opening positions",
    },
    {
      effect: "mirror",
      slot: "wardrobe",
      name: "Mirror Cape",
      text: "Dodge a red telegraph to regain 1 focus, once per turn.",
      synergy: "Mobile builds · read enemy intentions",
    },
    {
      effect: "velvet",
      slot: "wardrobe",
      name: "Velvet Ward",
      text: "Reduce ranged damage by 2 after armor.",
      synergy: "Any class · counter paparazzi and sentinels",
    },
    {
      effect: "quickchange",
      slot: "wardrobe",
      name: "Quick-change Jacket",
      text: "Casting a learned spell grants at least 3 shield.",
      synergy: "Illusionist / Director · spell defense",
    },
    {
      effect: "ghostlight",
      slot: "charm",
      name: "Ghostlight Locket",
      text: "A magic kill restores 3 health, once per action.",
      synergy: "Illusionist / Scream Queen · magic finishes",
    },
    {
      effect: "directors",
      slot: "charm",
      name: "Director’s Signet",
      text: "Deal +3 damage to any stunned enemy.",
      synergy: "Director / Scream Queen · control chains",
    },
    {
      effect: "golden",
      slot: "charm",
      name: "Golden Ticket",
      text: "Selling spare equipment at concessions restores 3 focus.",
      synergy: "Any class · recover focus while selling",
    },
    {
      effect: "moonstone",
      slot: "charm",
      name: "Moonstone Reel",
      text: "The first learned spell each scene costs 2 less focus.",
      synergy: "Spell builds · choose your opening spell",
    },
    {
      effect: "rhythm",
      slot: "charm",
      name: "Rhythm Reel",
      text: "Every third melee hit restores 2 focus.",
      synergy: "Hybrid builds · fight to fuel your spells",
    },
  ];
  const INVENTORY_LIMIT = 12;
  const modern = (s) => s.rules >= 2;
  const current = (s) => s.rules >= 3;
  const expedition = (s) => s.rules >= 4;
  const has = (s, effect) =>
    Object.values(s.equip).some((i) => i.effect === effect);
  const itemInfo = (item) =>
    ITEMS.find((i) => i.effect === item?.effect) || null;
  const potionHeal = (s) =>
    modern(s) ? (s.difficulty === "matinee" ? (current(s)?26:28) : 24) : 28;
  const kitCost = (s) =>
    modern(s) ? (s.difficulty === "premiere" ? 35 : 30) : 25;
  function spellText(s, key) {
    if (!modern(s)) return SPELLS[key].description;
    return {
      flare: "14 damage to a target within 6 tiles.",
      freeze: "6 damage and a short stun. Range 5. Boss stuns are brief.",
      mend: "Restore 12 health plus half your spell power.",
      flash: "7 damage and a short stun to enemies within 3 tiles.",
    }[key];
  }
  function armorDamage(amount, armor) {
    return Math.max(1, Math.ceil((amount * 10) / (10 + Math.max(0, armor))));
  }
  function grantFocus(s, amount) {
    s.mp = Math.min(s.maxMp, s.mp + amount);
  }
  const stuntShield=s=>current(s)?6+Math.min(3,Math.floor(((s.level||1)-1)/3)):8;
  function castCost(s, type, key) {
    const c = CLASSES.find((c) => c.id === s.classId),
      base = type === "spell" ? SPELLS[key]?.cost : current(s) && s.classId === "scream" ? 4 : c.cost;
    return Math.max(
      1,
      base -
        (current(s) && type === "skill" && s.classId === "noir" && s.lastAction === "step" ? 1 : 0) -
        (current(s) && type === "spell" && s.classId === "illusion" && s.lastCast === "skill" ? 1 : 0) -
        (modern(s) && type === "spell" && has(s, "moonstone") && !s.openingCast
          ? 2
          : 0),
    );
  }
  function stun(s, e, turns) {
    if(current(s)&&e.boss){
      if(e.stunWard){log(s,`${e.name}: composure resists the stun. Dodge its next attack.`,"danger");return;}
      e.stunWard=true;
      if(e.intent&&e.intent.label!=="RECOVERING")e.phase++;
      log(s,`${e.name} is interrupted. After this stun, its next attack resists interruption.`,"danger");
    }
    e.stun = modern(s) && e.boss ? Math.min(2, turns) : turns;
    e.intent = null;
  }
  function random(s) {
    let t = (s.rng += 0x6d2b79f5);
    t = Math.imul(t ^ (t >>> 15), t | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
    s.rng >>>= 0;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  }
  const int = (s, n) => Math.floor(random(s) * n);
  const dist = (a, b) => Math.abs(a.x - b.x) + Math.abs(a.y - b.y);
  const index = (s, x, y) => y * s.w + x;
  const walkable = (s, x, y) =>
    x >= 0 && y >= 0 && x < s.w && y < s.h && s.grid[index(s, x, y)] === 1;
  const biome = (s) => BIOMES[Math.min(2, Math.floor((s.floor - 1) / 5))];
  function log(s, text, type = "info") {
    s.log.push({ text, type, turn: s.turn });
    s.log = s.log.slice(-40);
  }
  function line(s, a, b) {
    // Canonical endpoints keep sight symmetric at tight set-wall corners.
    if (a.x > b.x || (a.x === b.x && a.y > b.y)) {
      const swap = a;
      a = b;
      b = swap;
    }
    let x = a.x,
      y = a.y;
    const dx = Math.abs(b.x - x),
      dy = Math.abs(b.y - y),
      sx = x < b.x ? 1 : -1,
      sy = y < b.y ? 1 : -1;
    let err = dx - dy;
    while (x !== b.x || y !== b.y) {
      const e = 2 * err;
      if (e > -dy) {
        err -= dy;
        x += sx;
      }
      if (e < dx) {
        err += dx;
        y += sy;
      }
      if (!walkable(s, x, y)) return false;
    }
    return true;
  }
  function visible(s) {
    const v = new Set();
    for (
      let y = Math.max(0, s.player.y - 7);
      y <= Math.min(s.h - 1, s.player.y + 7);
      y++
    )
      for (
        let x = Math.max(0, s.player.x - 7);
        x <= Math.min(s.w - 1, s.player.x + 7);
        x++
      ) {
        if (
          Math.hypot(x - s.player.x, y - s.player.y) <= 7 &&
          line(s, s.player, { x, y })
        ) {
          const i = index(s, x, y);
          v.add(i);
          s.seen[i] = 1;
          for (const [dx, dy] of [
            [1, 0],
            [-1, 0],
            [0, 1],
            [0, -1],
          ])
            if (
              !walkable(s, x + dx, y + dy) &&
              x + dx >= 0 &&
              y + dy >= 0 &&
              x + dx < s.w &&
              y + dy < s.h
            ) {
              v.add(index(s, x + dx, y + dy));
              s.seen[index(s, x + dx, y + dy)] = 1;
            }
        }
      }
    return v;
  }
  function makeEnemy(s, kind, x, y, boss = false) {
    const d = ENEMIES[kind] || ENEMIES.shade,
      scale = Math.floor((s.floor - 1) * 0.7);
    const bases = {
      rat: 18,
      paparazzi: 21,
      shade: 26,
      ghoul: 32,
      slime: 29,
      sentinel: 36,
    };
    const hp = modern(s)
      ? Math.ceil(
          (boss
            ? 52 + s.floor * 5
            : (bases[kind] || 26) + Math.floor((s.floor - 1) * 1.35)) *
            (s.difficulty === "premiere" ? (expedition(s) ? 1.06 : current(s) ? 1.08 : 1.15) : 1),
        )
      : boss
        ? 52 + s.floor * 5
        : d.hp + scale * 2;
    return {
      id: `e${s.floor}-${s.enemies.length}`,
      kind,
      x,
      y,
      hp,
      maxHp: hp,
      atk: modern(s)
        ? (boss
            ? 11 + Math.floor(s.floor * 0.8)
            : d.atk + 3 + Math.floor((s.floor - 1) * 0.55)) +
          (s.difficulty === "premiere" ? (current(s) ? 1 : 2) : 0)
        : boss
          ? 8 + Math.floor(s.floor * 0.7)
          : d.atk + scale,
      range: boss ? 1 : d.range,
      xp: boss ? 35 + s.floor * 3 : d.xp + scale,
      boss,
      name: boss ? biome(s).boss : d.name,
      alert: false,
      intent: null,
      stun: 0,
      phase: 0,
      ...(modern(s)
        ? {
            armor: kind === "sentinel" ? 4 : kind === "ghoul" ? 2 : 0,
            summoned: false,
          }
        : {}),
    };
  }
  function generate(s) {
    s.grid = Array(W * H).fill(0);
    s.w = W;
    s.h = H;
    s.seen = Array(W * H).fill(0);
    s.enemies = [];
    s.objects = [];
    s.rooms = [];
    s.player.shield = 0;
    if (modern(s)) {
      s.resupplies = 0;
      s.wardUsed = false;
      s.openingCast = false;
      s.guard = 0;
      s.primed = 0;
      s.lastAction = "";
      s.lastCast = "";
      s.exposed = 0;
    }
    const carve = (x, y) => {
      s.grid[index(s, x, y)] = 1;
    };
    const sceneW = modern(s) ? 29 : W,
      sceneH = modern(s) ? 21 : H,
      roomCount = modern(s) ? 6 : 8;
    for (let tries = 0; tries < 220 && s.rooms.length < roomCount; tries++) {
      const rw = 5 + int(s, 4),
        rh = 4 + int(s, 3),
        x = 1 + int(s, sceneW - rw - 2),
        y = 1 + int(s, sceneH - rh - 2);
      if (
        s.rooms.some(
          (r) =>
            x < r.x + r.w + 1 &&
            x + rw + 1 > r.x &&
            y < r.y + r.h + 1 &&
            y + rh + 1 > r.y,
        )
      )
        continue;
      const room = {
        x,
        y,
        w: rw,
        h: rh,
        cx: x + Math.floor(rw / 2),
        cy: y + Math.floor(rh / 2),
      };
      for (let yy = y; yy < y + rh; yy++)
        for (let xx = x; xx < x + rw; xx++) carve(xx, yy);
      if (s.rooms.length) {
        const r = s.rooms[s.rooms.length - 1];
        let xx = r.cx,
          yy = r.cy;
        while (xx !== room.cx) {
          carve(xx, yy);
          xx += Math.sign(room.cx - xx);
        }
        while (yy !== room.cy) {
          carve(xx, yy);
          yy += Math.sign(room.cy - yy);
        }
        carve(xx, yy);
      }
      s.rooms.push(room);
    }
    const first = s.rooms[0],
      last = s.rooms[s.rooms.length - 1];
    if (expedition(s)) {
      s.entry = {x:first.cx,y:first.cy};s.sceneTurns=0;s.sceneKills=0;
      if(s.floor>1)s.objects.push({type:"upstairs",...s.entry});
    }
    s.player.x = first.cx;
    s.player.y = first.cy;
    const used = new Set([index(s, first.cx, first.cy)]);
    function spot(room) {
      for (let n = 0; n < 80; n++) {
        const p = { x: room.x + int(s, room.w), y: room.y + int(s, room.h) },
          i = index(s, p.x, p.y);
        if (!used.has(i)) {
          used.add(i);
          return p;
        }
      }
      return null;
    }
    s.objects.push({ type: "exit", x: last.cx, y: last.cy });
    used.add(index(s, last.cx, last.cy));
    if (s.floor % 5 === 0) {
      const p = spot(last);
      if (p) s.enemies.push(makeEnemy(s, "boss", p.x, p.y, true));
    }
    for (let n = 1; n < s.rooms.length; n++) {
      const r = s.rooms[n];
      const pack = modern(s)
        ? s.floor % 5 === 0 && n === s.rooms.length - 1
          ? 0
          : n >= 3 && s.floor >= 3
            ? 2
            : 1
        : n === 1 && s.floor === 1
          ? 1
          : 1 + int(s, 2);
      for (let j = 0; j < pack; j++) {
        const p = spot(r);
        if (p) {
          const kinds = biome(s).enemy;
          s.enemies.push(makeEnemy(s, kinds[int(s, kinds.length)], p.x, p.y));
        }
      }
      const p = spot(r);
      if (p)
        s.objects.push({
          ...p,
          type: n % 3 === 0 ? "fountain" : n % 2 === 0 ? "chest" : "gold",
        });
    }
    // A guaranteed early chest and potion keep the opening useful across every seed.
    const chest = spot(first),
      potion = spot(first);
    if (chest) s.objects.push({ ...chest, type: "chest" });
    if (
      potion &&
      (!modern(s) ||
        s.floor === 1 ||
        (s.difficulty === "matinee" && (current(s) ? s.floor % 5 === 1 : s.floor % 3 === 1)))
    )
      s.objects.push({ ...potion, type: "potion" });
    if (s.floor % 3 === 0) {
      const p = spot(s.rooms[Math.min(2, s.rooms.length - 1)]);
      if (p) s.objects.push({ ...p, type: "book" });
    }
    log(
      s,
      `SCENE ${String(s.floor).padStart(2, "0")} / ${biome(s).name}`,
      "scene",
    );
    if (s.floor % 5 === 0)
      log(
        s,
        `${biome(s).boss} waits by the exit. Defeat the boss to break the seal.`,
        "danger",
      );
    if (current(s)) {
      const candidates = s.enemies.filter(e => !e.boss && dist(e, s.player) >= 7);
      if (s.floor >= 3 && candidates.length && random(s) < 0.22) {
        const e = candidates[int(s, candidates.length)];
        e.elite = random(s) < 0.5 ? "projector" : "slasher";
        e.name = e.elite === "projector" ? "Cursed Projectionist" : "Silver-screen Slasher";
        e.range = e.elite === "projector" ? 6 : 1;
        e.atk += 3; e.armor = 0; e.cooldown = 0;
      }
      if ([4,9,14].includes(s.floor)) {
        const p = spot(first);
        if (p) s.objects.push({ ...p, type: "concession", sold: [], item: loot(s) });
      }
      const fast=s.enemies.filter(e=>!e.boss&&!e.elite&&dist(e,s.player)>=7);
      if(s.floor>=3&&fast.length&&(s.floor===3||s.floor===8||random(s)<0.24)){
        const e=fast[int(s,fast.length)];e.tempo=s.floor===3?"runner":s.floor===8?"duelist":random(s)<0.5?"runner":"duelist";
        e.name=e.tempo==="runner"?"Reel Runner":"Double-take Duelist";e.range=1;
        e.hp=e.maxHp=Math.ceil(e.maxHp*(e.tempo==="runner"?0.75:0.9));e.atk=Math.max(1,Math.ceil(e.atk*0.85));e.armor=0;
      }
    }
    visible(s);
  }
  function create(
    classId = "stunt",
    seed = Date.now(),
    difficulty = "standard",
    rules = 4,
  ) {
    const c = CLASSES.find((c) => c.id === classId) || CLASSES[0],
      relaxed = difficulty === "matinee";
    const s = {
      version: VERSION,
      rules,
      runId: `${seed}-${c.id}`,
      seed: Number(seed) >>> 0,
      rng: Number(seed) >>> 0,
      classId: c.id,
      difficulty: relaxed
        ? "matinee"
        : difficulty === "premiere"
          ? "premiere"
          : "standard",
      floor: 1,
      level: 1,
      xp: 0,
      nextXp: 22,
      hp: c.hp + (relaxed ? (rules >= 3 ? 6 : 12) : 0),
      maxHp: c.hp + (relaxed ? (rules >= 3 ? 6 : 12) : 0),
      mp: c.mp,
      maxMp: c.mp,
      atk: c.atk,
      def: c.def,
      gold: 0,
      potions: relaxed ? 3 : difficulty === "premiere" && rules < 3 ? 1 : 2,
      turn: 0,
      kills: 0,
      bosses: 0,
      stars: 0,
      equip: {
        weapon: { name: c.weapon, power: 0, rarity: "Prop" },
        wardrobe: { name: "Opening-night costume", power: 0, rarity: "Prop" },
        charm: { name: "Roxy ticket stub", power: 0, rarity: "Prop" },
      },
      spells: [c.spell],
      quickSpell: "skill",
      inventory: [],
      reinforcements: [],
      unscoredKills: 0,
      talents: { power: 0, vitality: 0, arcana: 0 },
      player: { x: 0, y: 0, shield: 0 },
      enemies: [],
      objects: [],
      rooms: [],
      grid: [],
      seen: [],
      log: [],
      pending: null,
      ended: false,
      won: false,
      lastHit: null,
      guard: 0,
      primed: 0,
      lastAction: "",
      lastCast: "",
      wardUsed: false,
      openingCast: false,
      dodgeTurn: 0,
      procTurn: 0,
      healTurn: 0,
      meleeHits: 0,
      resupplies: 0,
      exposed: 0,
    };
    if (current(s)) {
      s.floorStart = 0; s.floorKills = 0; s.sceneResults = []; s.comboTurn = 0;
    }
    if(expedition(s)){s.floors=[];s.deepest=1;}
    generate(s);
    log(
      s,
      "Move with WASD / arrows or tap an adjacent tile. Bump enemies to attack. The world waits for you.",
      "good",
    );
    return s;
  }
  function stats(s) {
    return {
      atk: s.atk + s.equip.weapon.power + s.talents.power * (modern(s) ? 1 : 2),
      def: s.def + s.equip.wardrobe.power,
      magic: s.equip.charm.power + s.talents.arcana * (modern(s) ? 2 : 3),
    };
  }
  function loot(s) {
    if (modern(s)) {
      const options = ITEMS.filter((i) => !has(s, i.effect) || random(s) < 0.2),
        i = options[int(s, options.length)],
        roll = random(s),
        rank = roll > 0.94 ? 3 : roll > 0.64 ? 2 : 1;
      return {
        slot: i.slot,
        name: i.name,
        effect: i.effect,
        power: rank + Math.floor((s.floor - 1) / 5),
        rarity: ["", "Indie", "Studio", "Legendary"][rank],
      };
    }
    const slot = ["weapon", "wardrobe", "charm"][int(s, 3)],
      tier = Math.floor((s.floor - 1) / 5),
      roll = random(s);
    const rank = roll > 0.87 ? 3 : roll > 0.48 ? 2 : 1;
    const names = {
      weapon: [
        "Silver prop blade",
        "Boomstick",
        "Arc-light sabre",
        "Meteor microphone",
      ],
      wardrobe: [
        "Stunt vest",
        "Noir trench coat",
        "Velvet ward",
        "Starlight jacket",
      ],
      charm: [
        "Moonstone reel",
        "Director’s ring",
        "Ghostlight locket",
        "Golden ticket",
      ],
    };
    return {
      slot,
      name: names[slot][int(s, 4)],
      power: rank + tier,
      rarity: ["", "Indie", "Studio", "Legendary"][rank],
    };
  }
  function levelUp(s) {
    if (s.xp >= s.nextXp && !s.pending && !s.ended) {
      s.xp -= s.nextXp;
      s.level++;
      s.nextXp = Math.round(s.nextXp * 1.35);
      s.maxHp += modern(s) ? 3 : 4;
      s.hp = Math.min(
        s.maxHp,
        s.hp + (modern(s) ? (s.difficulty === "matinee" ? (current(s)?6:9) : 6) : 12),
      );
      s.maxMp += modern(s) ? 1 : 2;
      if (modern(s)) {
        grantFocus(s, 3);
        if (s.level % 3 === 0) s.atk++;
      } else {
        s.mp = s.maxMp;
        s.atk++;
      }
      s.pending = { type: "talent" };
      log(
        s,
        `Level ${s.level}! Health restored. Choose your next role.`,
        "good",
      );
    }
  }
  function hit(s, e, amount, source = "melee") {
    if (modern(s)) {
      if (source === "melee") {
        if (has(s, "breakaway") && s.player.shield > 0) amount += 3;
        if (has(s, "echo") && e.stun > 0) amount += 4;
        if (s.classId === "scream" && e.stun > 0) {
          amount += 4;
          if (current(s) && s.comboTurn !== s.turn + 1) {
            const focus=expedition(s)&&s.difficulty!=="premiere"?3:2;
            grantFocus(s, focus); s.hp = Math.min(s.maxHp, s.hp + 1); s.comboTurn = s.turn + 1;
            log(s, `Final Blow: +${focus} focus, +1 health for following up the stun.`, "good");
          }
        }
        if (s.primed) {
          amount += current(s) ? 3 : 4;
          s.primed = 0;
        }
        s.meleeHits++;
        if (has(s, "rhythm") && s.meleeHits % 3 === 0) {
          grantFocus(s, 2);
          log(s, "Rhythm Reel: +2 focus.", "good");
        }
      }
      if (source === "spell" && has(s, "arc")) amount += 3;
      if (e.stun > 0 && has(s, "directors")) amount += 3;
      if (e.stun > 0 && s.classId === "director" && s.procTurn !== s.turn + 1) {
        grantFocus(s, current(s) ? 2 : 1);
        s.procTurn = s.turn + 1;
      }
      if (e.armor && !(current(s) && s.classId === "noir" && source === "skill" && s.lastAction === "step")) amount = armorDamage(amount, e.armor);
    }
    e.hp -= amount;
    s.lastHit = { x: e.x, y: e.y, amount, turn: s.turn };
    log(s, `${e.name}: −${amount} HP.`);
    if (e.hp <= 0) {
      const rewarded=e.boss||rewardBudget(s)>0;
      emit(s,e.boss?"death-"+({5:"censor",10:"horror",15:"executive"}[s.floor]||"executive"):"death-mob",e,e,[],e.boss?e.name+" DEFEATED":"",{sprite:e.boss?["censor","horror","boss"][Math.floor((s.floor-1)/5)]:e.tempo||e.elite||e.kind});
      if (!current(s) || !e.summoned) s.kills++;
      if(expedition(s) && !e.summoned)s.sceneKills++;
      if(!e.summoned&&!rewarded){s.unscoredKills=(s.unscoredKills||0)+1;log(s,`Scene ${s.floor} grind limit reached: no XP, gold, loot or kill points.`);}
      s.xp += e.summoned ? 0 : e.boss ? e.xp : Math.min(e.xp,rewardBudget(s));
      s.gold += e.summoned||!rewarded ? 0 : e.boss ? 30 + s.floor * 3 : 2 + int(s, 5);
      if (modern(s) && !e.summoned) {
        grantFocus(
          s,
          (s.classId === "illusion" ? 2 : 1) +
            (s.difficulty === "matinee" && !current(s) ? 1 : 0),
        );
        const heal =
          source === "melee" && has(s, "blood")
            ? 2
            : source !== "melee" && has(s, "ghostlight")
              ? 3
              : 0;
        if (heal && s.healTurn !== s.turn + 1) {
          s.hp = Math.min(s.maxHp, s.hp + heal);
          s.healTurn = s.turn + 1;
          log(s, `Your prop restores ${heal} health on the finish.`, "good");
        }
      }
      if (e.boss) {
        s.bosses++;
        s.stars++;
        s.potions += modern(s) ? 1 : 2;
        s.hp = Math.min(s.maxHp, s.hp + (modern(s) ? 10 : 20));
        log(
          s,
          `${e.name} falls. Exit unsealed. +1 festival star, +${modern(s) ? 1 : 2} tonic${modern(s) ? "" : "s"}.`,
          "good",
        );
        if(s.objects.length<100)s.objects.push({ type: "chest", x: e.x, y: e.y });
      } else if (!e.summoned && rewarded && s.objects.length<100) {
        const drop = random(s);
        if (drop < (modern(s) ? 0.06 : 0.12))
          s.objects.push({ type: "chest", x: e.x, y: e.y });
        else if (drop < (modern(s) ? 0.15 : 0.28))
          s.objects.push({ type: "potion", x: e.x, y: e.y });
      }
      s.enemies = s.enemies.filter((v) => v.hp > 0);
    }
  }
  function damage(s, amount, name, attacker = null) {
    let incoming = modern(s)
      ? armorDamage(amount, stats(s).def - (s.exposed > s.turn ? 2 : 0))
      : Math.max(
          1,
          amount - stats(s).def - (s.difficulty === "matinee" ? 2 : 0),
        );
    if (modern(s)) {
      if (s.difficulty === "matinee") incoming = Math.max(1, incoming - (current(s)?1:2));
      if (attacker?.range > 1 && has(s, "velvet"))
        incoming = Math.max(1, incoming - 2);
      if (has(s, "trench") && !s.wardUsed) {
        incoming = Math.max(0, incoming - 6);
        s.wardUsed = true;
        log(s, "Noir Trench Coat absorbs the opening hit.", "good");
      }
      if (s.guard) incoming = Math.ceil(incoming * 0.55);
    }
    const blocked = Math.min(s.player.shield, incoming);
    s.player.shield -= blocked;
    const n = incoming - blocked;
    s.hp -= n;
    if (modern(s) && n && attacker?.kind === "slime" && !attacker.elite && !attacker.tempo) {
      s.exposed = s.turn + 3;
      log(s, "Celluloid acid: −2 armor for 3 turns.", "danger");
    }
    log(
      s,
      n
        ? `${name}: you take ${n} damage.`
        : `Your stunt shield absorbs ${name}’s strike.`,
      n ? "danger" : "good",
    );
    if (s.hp <= 0) {
      s.hp = 0;
      s.ended = true;
      s.pending = null;
      log(
        s,
        `CUT. ${name} ended this take on scene ${s.floor}. Your festival stars survive.`,
        "danger",
      );
    }
  }
  function bossMove(s,e){
    const mode=e.phase%3,tiles=[],add=(x,y)=>{if(walkable(s,x,y)&&!tiles.some(p=>p.x===x&&p.y===y)&&tiles.length<25)tiles.push({x,y});};
    const square=(at,r)=>{for(let y=at.y-r;y<=at.y+r;y++)for(let x=at.x-r;x<=at.x+r;x++)add(x,y);};
    const ray=(width)=>{const horizontal=Math.abs(e.x-s.player.x)>=Math.abs(e.y-s.player.y),dx=horizontal?Math.sign(s.player.x-e.x):0,dy=horizontal?0:Math.sign(s.player.y-e.y);for(let n=1;n<=7;n++){if(!walkable(s,e.x+dx*n,e.y+dy*n))break;for(let w=-width;w<=width;w++)add(e.x+dx*n+dy*w,e.y+dy*n+dx*w);}};
    let label;
    if(s.floor===5){
      label=["CENSOR’S CROSS","FINAL CUT BEAM","REDACTION RING"][mode];
      if(mode===0){for(let n=-2;n<=2;n++){add(s.player.x+n,s.player.y);add(s.player.x,s.player.y+n);}}
      if(mode===1)ray(0);
      if(mode===2)for(let y=e.y-3;y<=e.y+3;y++)for(let x=e.x-3;x<=e.x+3;x++){const d=dist(e,{x,y});if(d>=2&&d<=3)add(x,y);}
    }else if(s.floor===10){
      label=["MONSTER SMASH","TOXIC TAKE","HORROR HOWL"][mode];
      if(mode===0)square(s.player,1);
      if(mode===1){ray(0);add(s.player.x,s.player.y);add(s.player.x+1,s.player.y);add(s.player.x-1,s.player.y);add(s.player.x,s.player.y+1);add(s.player.x,s.player.y-1);}
      if(mode===2)for(let y=e.y-2;y<=e.y+2;y++)for(let x=e.x-2;x<=e.x+2;x++)if(dist(e,{x,y})<=2)add(x,y);
    }else{
      label=["HOSTILE TAKEOVER","CONTRACT SWEEP","CASTING CALL"][mode];
      if(mode===0)square(s.player,1);
      if(mode===1)ray(1);
      if(mode===2){square(e,1);for(const [dx,dy] of [[1,0],[-1,0],[0,1],[0,-1]]){if(s.enemies.filter(v=>v.summoned).length>=2)break;const x=e.x+dx,y=e.y+dy;if(!walkable(s,x,y)||dist({x,y},s.player)===0||s.enemies.some(v=>v.x===x&&v.y===y))continue;const extra=makeEnemy(s,"shade",x,y);extra.summoned=true;extra.hp=extra.maxHp=Math.ceil(extra.maxHp*0.45);extra.atk=Math.ceil(extra.atk*0.7);extra.id=`summon-${s.turn}-${dx}-${dy}`;extra.alert=true;s.enemies.push(extra);emit(s,"enemy-summon",e,extra,[extra],"UNDERSTUDY");}}
    }
    // Scenery and summoned bodies must not turn a two-turn tell into a forced hit.
    const reachable=[{...s.player,n:0}],seen=new Set([`${s.player.x},${s.player.y}`]);
    for(let i=0;i<reachable.length;i++){const p=reachable[i];if(p.n===2)continue;for(const [dx,dy] of [[1,0],[-1,0],[0,1],[0,-1]]){const x=p.x+dx,y=p.y+dy,key=`${x},${y}`;if(seen.has(key)||!walkable(s,x,y)||s.enemies.some(v=>v.hp>0&&v.x===x&&v.y===y))continue;seen.add(key);reachable.push({x,y,n:p.n+1});}}
    if(!reachable.some(p=>!tiles.some(t=>t.x===p.x&&t.y===p.y))){const gap=reachable.sort((a,b)=>b.n-a.n)[0],i=tiles.findIndex(t=>t.x===gap.x&&t.y===gap.y);if(i>=0)tiles.splice(i,1);}
    e.intent={tiles,delay:1,label};
  }
  function enemiesTurn(s, approachedFrom = null) {
    for (const e of [...s.enemies]) {
      if (s.ended) break;
      if (e.hp <= 0) continue;
      if (e.stun > 0) {
        e.stun--;
        e.intent = null;
        continue;
      }
      const d = dist(e, s.player);
      if (d <= 7 && line(s, e, s.player)) e.alert = true;
      if (!e.alert) continue;
      if (e.intent) {
        if(e.intent.label==="RECOVERING"){e.intent=null;continue;}
        if (modern(s) && e.intent.delay > 0) {
          e.intent.delay--;
          continue;
        }
        const inDanger = e.intent.tiles.some(
          (p) => p.x === s.player.x && p.y === s.player.y,
        );
        const label=e.intent.label,toxic=label.startsWith("TOXIC GROUND");
        const attackKey={"CENSOR’S CROSS":"censor","FINAL CUT BEAM":"censor-beam","REDACTION RING":"censor-ring","MONSTER SMASH":"horror","TOXIC TAKE":"horror-toxic","HORROR HOWL":"horror-howl","HOSTILE TAKEOVER":"executive","CONTRACT SWEEP":"executive-sweep","CASTING CALL":"executive-cast"}[label]||(toxic?"horror-toxic":e.tempo||e.elite||e.kind);
        emit(s,"enemy-"+attackKey,e,e.intent.tiles[0]||s.player,e.intent.tiles,e.intent.label);
        if (inDanger && !(e.elite === "projector" && !line(s,e,s.player))) {
          const blows=e.tempo==="duelist"?2:1;
          for(let blow=0;blow<blows&&!s.ended;blow++)damage(s,toxic?Math.ceil(e.atk*0.4):blows===2?Math.ceil(e.atk*0.65):e.atk,blows===2?`${e.name} (${blow+1}/2)`:toxic?"Toxic ground":e.name,e);
        }
        else if (d <= 8) {
          log(s, `${e.name} misses. Good footwork.`, "good");
          if (modern(s) && has(s, "mirror") && s.dodgeTurn !== s.turn) {
            grantFocus(s, 1);
            s.dodgeTurn = s.turn;
            log(s, "Mirror Cape: +1 focus for the dodge.", "good");
          }
        }
        if (current(s) && e.elite) {
          if (e.elite === "slasher" && e.intent.landing && walkable(s,e.intent.landing.x,e.intent.landing.y) && dist(e.intent.landing,s.player)>0 && !s.enemies.some(v=>v!==e && dist(v,e.intent.landing)===0)) {
            e.x=e.intent.landing.x; e.y=e.intent.landing.y;
          }
          e.cooldown = 2;
        }
        if(current(s)&&e.boss){
          e.stunWard=false;
          if(label==="TOXIC TAKE"||label==="TOXIC GROUND · 2"){e.intent={tiles:e.intent.tiles,label:label==="TOXIC TAKE"?"TOXIC GROUND · 2":"TOXIC GROUND · 1"};continue;}
          e.intent={tiles:[],label:"RECOVERING"};
        }else e.intent = null;
        e.phase++;
        continue;
      }
      // Entering a ready melee foe's reach spends your initiative. Its strike
      // replaces its normal action; arriving foes and queued attacks keep theirs.
      if(current(s)&&approachedFrom&&!e.boss&&!e.elite&&e.range===1&&
        !(e.kind==="ghoul"&&!e.tempo)&&dist(e,approachedFrom)>1&&d===1&&line(s,e,s.player)){
        emit(s,"enemy-"+(e.tempo||e.kind),e,s.player,[{...s.player}],"STRIKE");
        damage(s,e.atk,e.name,e);e.phase++;continue;
      }
      if (current(s) && e.elite) {
        if (e.cooldown > 0) { e.cooldown--; continue; }
        if (d <= 6 && line(s,e,s.player)) {
          if (e.elite === "projector" && d <= 2 && e.phase % 2 === 0) {
            const retreat = [[1,0],[-1,0],[0,1],[0,-1]].map(([dx,dy])=>({x:e.x+dx,y:e.y+dy})).find(p=>walkable(s,p.x,p.y)&&dist(p,s.player)>d&&!s.enemies.some(v=>v!==e&&dist(v,p)===0));
            if (retreat) { e.x=retreat.x; e.y=retreat.y; e.phase++; continue; }
          }
          const horizontal = Math.abs(e.x-s.player.x)>=Math.abs(e.y-s.player.y);
          const dx=horizontal?Math.sign(s.player.x-e.x):0, dy=horizontal?0:Math.sign(s.player.y-e.y);
          const tiles=[];
          if (e.elite === "projector") {
            for(let offset=-1;offset<=1;offset++) { const p={x:s.player.x+dx*offset,y:s.player.y+dy*offset}; if(walkable(s,p.x,p.y))tiles.push(p); }
          } else if (e.x === s.player.x || e.y === s.player.y) {
            for(let n=1;n<=Math.min(d,4);n++){ const p={x:e.x+dx*n,y:e.y+dy*n}; if(!walkable(s,p.x,p.y))break; tiles.push(p); }
          }
          if (tiles.length && (e.elite === "projector" || d <= 4)) {
            e.intent={tiles, delay:1, label:e.elite === "projector"?"PROJECTOR BEAM":"SLASHER RUSH", ...(e.elite === "slasher"?{landing:tiles[tiles.length-1]}:{})};
            continue;
          }
        }
      }
      if(current(s)&&e.boss&&d<=7&&line(s,e,s.player)){bossMove(s,e);continue;}
      if (!current(s) && e.boss && e.phase % 3 === 2 && d <= 6 && line(s, e, s.player)) {
        const tiles = [];
        for (let yy = s.player.y - 1; yy <= s.player.y + 1; yy++)
          for (let xx = s.player.x - 1; xx <= s.player.x + 1; xx++)
            if (
              walkable(s, xx, yy) &&
              (s.floor !== 5 || xx === s.player.x || yy === s.player.y)
            )
              tiles.push({ x: xx, y: yy });
        e.intent = {
          tiles,
          ...(modern(s) ? { delay: 1 } : {}),
          label:
            s.floor === 5
              ? "CENSOR’S CROSS"
              : s.floor === 10
                ? "MONSTER SMASH"
                : "HOSTILE TAKEOVER",
        };
        if (
          s.floor === 15 &&
          (modern(s)
            ? s.enemies.filter((v) => v.summoned).length < 2
            : s.enemies.length < 18)
        ) {
          for (const [dx, dy] of [
            [1, 0],
            [-1, 0],
            [0, 1],
            [0, -1],
          ]) {
            const x = e.x + dx,
              y = e.y + dy;
            if (
              walkable(s, x, y) &&
              dist({ x, y }, s.player) > 0 &&
              !s.enemies.some((v) => v.x === x && v.y === y)
            ) {
              const extra = makeEnemy(s, "shade", x, y);
              if (modern(s)) {
                extra.summoned = true;
                extra.hp = extra.maxHp = Math.ceil(extra.maxHp * 0.45);
                extra.atk = Math.ceil(extra.atk * 0.7);
              }
              extra.id = `summon-${s.turn}-${e.phase}`;
              extra.alert = true;
              s.enemies.push(extra);
              emit(s,"enemy-summon",e,extra,[extra],"UNDERSTUDY");
              log(
                s,
                "The Executive calls in a silver-screen understudy.",
                "danger",
              );
              break;
            }
          }
        }
        continue;
      }
      if (
        d <= (modern(s) && !e.elite && !e.tempo && e.kind === "ghoul" ? 3 : e.range) &&
        line(s, e, s.player)
      ) {
        const tiles = [{ x: s.player.x, y: s.player.y }];
        if (modern(s) && !e.elite && !e.tempo && e.kind === "paparazzi" && s.floor >= 3) {
          const horizontal =
            Math.abs(e.x - s.player.x) >= Math.abs(e.y - s.player.y);
          for (const side of [-1, 1]) {
            const p = {
              x: s.player.x + (horizontal ? 0 : side),
              y: s.player.y + (horizontal ? side : 0),
            };
            if (walkable(s, p.x, p.y)) tiles.push(p);
          }
        }
        e.intent = {
          tiles,
          label:
            e.tempo === "duelist" ? "DOUBLE STRIKE · 2 HITS" : modern(s) && e.kind === "ghoul" && !e.tempo
              ? "BOOM SWING"
              : e.range > 1
                ? "FLASH SHOT"
                : "STRIKE",
        };
        continue;
      }
      if (d > 14) continue;
      const start={x:e.x,y:e.y};
      for(let stride=0;stride<(e.tempo==="runner"?2:1);stride++){
        const step=path(s,e,s.player,true);
        if(!step||dist(step,s.player)===0||s.enemies.some(o=>o!==e&&o.hp>0&&o.x===step.x&&o.y===step.y))break;
        e.x=step.x;e.y=step.y;
      }
      if(e.tempo==="runner"){
        const steps=dist(start,e);
        if(steps>0)emit(s,"enemy-runner",start,e,[],steps===2?"DOUBLE STEP":"CLOSING STRIKE");
        // Two actions: two steps, or one step followed by one melee strike.
        if(steps===1&&dist(e,s.player)===1&&line(s,e,s.player)){
          emit(s,"enemy-runner",e,s.player,[{...s.player}],"QUICK STRIKE");
          damage(s,e.atk,e.name,e);e.phase++;
        }
      }
    }
  }
  const rewardCap = floor => 2+Math.ceil(floor/2);
  function rewardBudget(s){
    const cap=rewardCap(s.floor);if(s.level>=cap)return 0;
    let budget=s.nextXp-s.xp,next=s.nextXp;
    for(let level=s.level+1;level<cap;level++){next=Math.round(next*1.35);budget+=next;}
    return Math.max(0,budget);
  }
  // Only time spent acting on this floor advances its clock. Menus and other floors do not.
  function reinforcementTurn(s){
    if(s.ended)return;
    const clocks=s.reinforcements||=([]);
    let clock=clocks.find(c=>c.floor===s.floor);
    if(!clock){clock={floor:s.floor,turns:0,next:10+int(s,21),serial:0};clocks.push(clock);}
    clock.turns++;
    if(clock.turns<clock.next)return;
    clock.next=clock.turns+10+int(s,21);
    if(s.enemies.length>=60||s.enemies.filter(e=>e.reinforcement).length>=8)return;
    const vis=visible(s),queue=[{...s.player}],seen=new Set([index(s,s.player.x,s.player.y)]),spots=[];
    for(let i=0;i<queue.length;i++){
      const p=queue[i],d=dist(p,s.player);
      if(d>=6&&d<=12&&!vis.has(index(s,p.x,p.y))&&!s.enemies.some(e=>dist(e,p)===0)&&!s.objects.some(o=>dist(o,p)===0))spots.push(p);
      for(const [dx,dy]of [[0,-1],[1,0],[0,1],[-1,0]]){const q={x:p.x+dx,y:p.y+dy},k=index(s,q.x,q.y);if(walkable(s,q.x,q.y)&&!seen.has(k)){seen.add(k);queue.push(q);}}
    }
    if(!spots.length)return;
    const p=spots[int(s,spots.length)],kinds=biome(s).enemy,e=makeEnemy(s,kinds[int(s,kinds.length)],p.x,p.y);
    e.id=`reinforce-${s.floor}-${++clock.serial}`;e.reinforcement=true;e.alert=true;s.enemies.push(e);

  }
  function path(s, from, to, ignoreEnemies = false, knownOnly = false) {
    const q = [{ x: from.x, y: from.y, first: null }],
      seen = new Set([index(s, from.x, from.y)]);
    for (let i = 0; i < q.length; i++) {
      const p = q[i];
      for (const [dx, dy] of [
        [0, -1],
        [1, 0],
        [0, 1],
        [-1, 0],
      ]) {
        const x = p.x + dx,
          y = p.y + dy,
          key = index(s, x, y);
        if (!walkable(s, x, y) || seen.has(key) || (knownOnly && !s.seen[key]))
          continue;
        if (
          !ignoreEnemies &&
          s.enemies.some((e) => e.x === x && e.y === y) &&
          !(x === to.x && y === to.y)
        )
          continue;
        const first = p.first || { x, y };
        if (x === to.x && y === to.y) return first;
        seen.add(key);
        q.push({ x, y, first });
      }
    }
    return null;
  }
  function collect(s) {
    if (!modern(s)) {
      collectOne(s);
      return;
    }
    for (
      let n = 0;
      n < 100 &&
      !s.pending &&
      s.objects.some(
        (o) => !["exit", "upstairs", "concession", "equipment"].includes(o.type) && o.x === s.player.x && o.y === s.player.y,
      );
      n++
    )
      collectOne(s);
  }
  function collectOne(s) {
    const obj = s.objects.find(
      (o) => o.x === s.player.x && o.y === s.player.y && !["exit", "upstairs", "concession", "equipment"].includes(o.type),
    );
    if (!obj) return;
    s.objects = s.objects.filter((o) => o !== obj);
    if (obj.type === "gold") {
      const n = 10 + int(s, 12);
      s.gold += n;
      log(s, `Recovered ${n} box-office gold.`, "good");
    }
    if (obj.type === "potion") {
      s.potions++;
      log(s, "Found a healing tonic. Press H to use it.", "good");
    }
    if (obj.type === "fountain") {
      s.hp = Math.min(
        s.maxHp,
        s.hp + (modern(s) ? (s.difficulty === "matinee" ? (current(s)?12:16) : 10) : 22),
      );
      if (modern(s)) grantFocus(s, 4);
      else s.mp = s.maxMp;
      log(
        s,
        modern(s)
          ? `Green room: +${s.difficulty === "matinee" ? (current(s)?12:16) : 10} health, +4 focus.`
          : "Green room: +22 health. Focus fully restored.",
        "good",
      );
    }
    if (obj.type === "chest") {
      s.pending = { type: "loot", item: loot(s) };
      log(s, "Prop trunk opened. Compare your find.", "good");
    }
    if (obj.type === "book") {
      const choices = Object.keys(SPELLS).filter((k) => !s.spells.includes(k));
      if (choices.length) {
        const key = choices[int(s, choices.length)];
        s.spells.push(key);
        log(
          s,
          `Learned ${SPELLS[key].name}. Open your spellbook to cast it.`,
          "good",
        );
      } else {
        s.mp = s.maxMp;
        log(s, "A familiar script restores all focus.", "good");
      }
    }
  }
  function inventorySafe(s) {return !s.enemies.some(e=>e.alert&&dist(e,s.player)<8);}
  const sellValue = item => 8+item.power*3;
  const shopFloor = floor => [4,9,14].includes(floor);
  function atShop(s) {return shopFloor(s.floor)&&s.objects.some(o=>o.type==="concession"&&dist(o,s.player)===0);}
  // Transient presentation events never enter the save, RNG, or combat rules.
  const effects = new WeakMap();
  function emit(s,key,from,to,tiles=[],label="",extra={}) {
    effects.get(s)?.push({...extra,key,from:{x:from.x,y:from.y},to:{x:to.x,y:to.y},tiles:tiles.map(p=>({x:p.x,y:p.y})),label,floor:s.floor});
  }
  function act(s,a) {
    effects.set(s,[]);
    const before=s.turn,result=perform(s,a), fx=effects.get(s);
    if(result.ok&&s.turn>before&&!s.ended){
      const hp=s.hp,mp=s.mp;
      if(s.turn%8===0)s.hp=Math.min(s.maxHp,s.hp+1);
      if(s.turn%6===0)s.mp=Math.min(s.maxMp,s.mp+1);
      if(s.hp>hp||s.mp>mp)log(s,`Natural recovery: +${s.hp-hp} health, +${s.mp-mp} focus.`,"good");
    }
    effects.delete(s);
    return {...result,effects:result.ok?fx:[]};
  }
  function canTarget(s, e, range) {
    return (
      e &&
      e.hp > 0 &&
      dist(e, s.player) <= range &&
      line(s, s.player, e) &&
      visible(s).has(index(s, e.x, e.y))
    );
  }
  function perform(s, a) {
    if (s.ended) return { ok: false, reason: "This take has ended." };
    if (a.type === "resupply") return { ok: false, reason: "Purchases are only available at a concession stand." };
    if (a.type === "salvageItem" || (a.type === "choose" && a.choice === "salvage")) return {ok:false,reason:"Sell spare equipment at concessions on floors 4, 9, and 14."};
    if (a.type === "pickup") {
      if(s.pending)return {ok:false,reason:"Finish your current choice first."};
      const o=s.objects.find(o=>o.type==="equipment"&&dist(o,s.player)===0);
      if(!o)return {ok:false,reason:"No equipment here to pick up."};
      s.objects.splice(s.objects.indexOf(o),1);s.pending={type:"loot",item:{...o.item}};return {ok:true};
    }
    if (["equipItem","sellItem","dropItem"].includes(a.type)) {
      if(!Number.isInteger(a.index)||a.index<0||a.index>=(s.inventory||[]).length)return {ok:false,reason:"Choose an item in your inventory."};
      if(s.pending && !(s.pending.type==="loot"&&a.type==="dropItem"))return {ok:false,reason:"Finish your current choice first."};
      if(!s.pending && !inventorySafe(s))return {ok:false,reason:"Move safely away from alerted foes before changing equipment."};
      if(a.type==="sellItem"){
        if(!atShop(s))return {ok:false,reason:"Stand at a concession counter to sell equipment."};
        const [item]=s.inventory.splice(a.index,1);s.gold+=sellValue(item);
        if(modern(s)&&has(s,"golden")){grantFocus(s,3);log(s,"Golden Ticket: +3 focus from the sale.","good");}
        log(s,`${item.name} sold for ${sellValue(item)} gold.`,"good");return {ok:true};
      }
      if(a.type==="dropItem"){
        if(s.objects.length>=100)return {ok:false,reason:"No room on this floor. Sell equipment at concessions."};
        const [item]=s.inventory.splice(a.index,1);s.objects.push({x:s.player.x,y:s.player.y,type:"equipment",item});
        log(s,`${item.name} left here. Press E on this tile to retrieve it.`);return {ok:true};
      }
    }
    if (s.pending) {
      if (a.type === "choose") {
        const p = s.pending;
        s.pending = null;
        if (
          p.type === "talent" &&
          ["power", "vitality", "arcana"].includes(a.choice)
        ) {
          s.talents[a.choice]++;
          if (a.choice === "vitality") {
            s.maxHp += modern(s) ? 6 : 10;
            s.hp += modern(s) ? 6 : 10;
            if (!modern(s)) s.def++;
          }
          if (a.choice === "arcana") {
            s.maxMp += modern(s) ? 2 : 4;
            if (modern(s)) grantFocus(s, 2);
            else s.mp = s.maxMp;
          }
          log(s, `Talent: ${a.choice}. Your build grows.`, "good");
        } else if (
          p.type === "loot" &&
          ["equip", "store", "leave"].includes(a.choice)
        ) {
          if(a.choice==="store" && (s.inventory||[]).length>=INVENTORY_LIMIT){s.pending=p;return {ok:false,reason:"Inventory full. Equip this find, leave it here, or open Inventory to make space."};}
          if(a.choice==="equip" && (s.inventory||[]).length>=INVENTORY_LIMIT && s.objects.length>=100){s.pending=p;return {ok:false,reason:"No floor space for your previous gear. Open Inventory to make space."};}
          if(a.choice==="leave"&&s.objects.length>=100){s.pending=p;return {ok:false,reason:"No room on this floor. Pick up or equip this find after making space."};}
          if (a.choice === "equip") {
            const { slot, ...item } = p.item;
            const previous={slot,...s.equip[slot]};
            if((s.inventory||[]).length>=INVENTORY_LIMIT)s.objects.push({x:s.player.x,y:s.player.y,type:"equipment",item:previous});
            else (s.inventory ||= []).push(previous);
            s.equip[slot] = item;
            log(s, `Equipped ${item.name}; previous gear ${(s.inventory||[]).includes(previous)?"stored":"left here. Press E to retrieve it"}.`, "good");
          } else if(a.choice==="store") {
            (s.inventory ||= []).push({...p.item});
            log(s, `Stored ${p.item.name} in your inventory.`, "good");
          } else {s.objects.push({x:s.player.x,y:s.player.y,type:"equipment",item:{...p.item}});log(s,`${p.item.name} left here. Press E on this tile to retrieve it.`);}
        } else {
          s.pending = p;
          return { ok: false, reason: "Choose an option." };
        }
        if (modern(s) && !s.pending) collect(s);
        levelUp(s);
        return { ok: true };
      }
      return { ok: false, reason: "Make your choice first." };
    }
    if (a.type === "equipSpell") {
      if (a.spell !== "skill" && !(Object.prototype.hasOwnProperty.call(SPELLS,a.spell) && s.spells.includes(a.spell))) {
        return { ok: false, reason: "Choose your class ability or a learned spell." };
      }
      s.quickSpell = a.spell;
      return { ok: true };
    }
    let used = false,
      actionKind = a.type;
    const previousPosition={x:s.player.x,y:s.player.y};
    const previousAction = s.lastAction;
    if(a.type==="equipItem"){
      const {slot,...item}=s.inventory[a.index],old={slot,...s.equip[slot]};
      s.equip[slot]=item;s.inventory[a.index]=old;
      log(s,`Equipped ${item.name}; ${old.name} is now a spare.`,"good");
      used=true;actionKind="gear";
    }
    if (a.type === "move") {
      const dx = Number(a.dx),
        dy = Number(a.dy);
      if (
        !Number.isInteger(dx) ||
        !Number.isInteger(dy) ||
        Math.abs(dx) + Math.abs(dy) !== 1
      )
        return { ok: false, reason: "Move one adjacent tile." };
      const x = s.player.x + dx,
        y = s.player.y + dy;
      if (!walkable(s, x, y))
        return { ok: false, reason: "The set wall blocks your way." };
      const e = s.enemies.find((e) => e.x === x && e.y === y);
      if (e) {
        hit(s, e, stats(s).atk + int(s, 3));
        actionKind = "melee";
      } else {
        s.player.x = x;
        s.player.y = y;
        actionKind = "step";
      }
      used = true;
    }
    if (a.type === "wait") {
      if (modern(s)) {
        s.guard = 1;
        log(s, "Guard: incoming damage reduced by 45% this turn.");
      } else s.mp = Math.min(s.maxMp, s.mp + 1);
      used = true;
    }
    if (a.type === "buy") {
      const shop = s.objects.find(o => o.type === "concession" && dist(o, s.player) === 0);
      if (!current(s) || !shop || !atShop(s)) return { ok: false, reason: "Stand at a concession counter on floor 4, 9, or 14 first." };
      const offer = shopOffers(s, shop).find(o => o.id === a.choice);
      if (!offer || offer.sold) return { ok: false, reason: "That item is sold out." };
      if (s.enemies.some(e => e.alert && dist(e, s.player) < 8)) return { ok: false, reason: "Lose the alerted foes before shopping." };
      if (s.gold < offer.price) return { ok: false, reason: "Not enough gold for that concession." };
      if ((a.choice === "soda" && s.mp === s.maxMp) || (a.choice === "meal" && s.hp === s.maxHp && s.mp === s.maxMp)) return { ok: false, reason: "Save it for when you need recovery." };
      s.gold -= offer.price; if(a.choice==="prop")shop.sold.push(a.choice);
      if (a.choice === "tonic") s.potions += 2;
      if (a.choice === "soda") grantFocus(s, 8);
      if (a.choice === "meal") { s.hp = Math.min(s.maxHp, s.hp + 18); grantFocus(s, 4); }
      if (a.choice === "prop") s.pending = { type: "loot", item: { ...shop.item } };
      log(s, `Concessions: ${offer.name}, ${offer.price} gold.`, "good");
      used = true;
    }
    if (a.type === "potion") {
      if (!s.potions)
        return {
          ok: false,
          reason: "No tonics left. Find trunks or a green room.",
        };
      if (s.hp === s.maxHp)
        return { ok: false, reason: "Health is already full." };
      s.potions--;
      s.hp = Math.min(s.maxHp, s.hp + potionHeal(s));
      log(s, `Healing tonic: +${potionHeal(s)} health.`, "good");
      used = true;
    }
    if (a.type === "skill" || a.type === "spell") {
      const c = CLASSES.find((c) => c.id === s.classId),
        key = a.spell,
        spell = a.type === "spell" ? SPELLS[key] : null;
      if (a.type === "spell" && (!spell || !s.spells.includes(key)))
        return { ok: false, reason: "That spell is not in your book." };
      const cost = castCost(s, a.type, key);
      if (s.mp < cost)
        return {
          ok: false,
          reason: modern(s)
            ? "Not enough focus. Defeat foes or find a green room to recover it."
            : "Not enough focus. Wait a turn to recover 1.",
        };
      const e = s.enemies.find((e) => e.id === a.target),
        magic =
          stats(s).magic +
          (modern(s) &&
          s.classId === "illusion" &&
          s.lastCast &&
          s.lastCast !== (spell ? key : "skill")
            ? (current(s)?5:3)
            : 0);
      const targeted = spell
        ? spell.range
        : s.classId === "noir"
          ? 7
          : s.classId === "illusion"
            ? 6
            : 0;
      if (targeted && !canTarget(s, e, targeted))
        return {
          ok: false,
          reason: `Select a visible enemy within ${targeted} tiles and a clear line.`,
        };
      if (spell && key === "mend" && s.hp === s.maxHp)
        return { ok: false, reason: "Health is already full." };
      emit(s,spell?key:s.classId,s.player,targeted?e:s.player,[],spell?spell.name:c.skill);
      s.mp -= cost;
      if (spell) {
        if (key === "mend") {
          if (s.hp === s.maxHp)
            return { ok: false, reason: "Health is already full." };
          s.hp = Math.min(
            s.maxHp,
            s.hp + (modern(s) ? 12 + Math.floor(magic / 2) : 18 + magic),
          );
          log(s, "Movie Magic restores your health.", "good");
        } else if (key === "flash") {
          for (const v of [...s.enemies])
            if (canTarget(s, v, 3)) {
              stun(s, v, 2);
              hit(s, v, (modern(s) ? 7 : 9) + magic, "spell");
            }
        } else {
          if (key === "freeze") {
            stun(s, e, modern(s) ? 2 : 3);
          }
          hit(
            s,
            e,
            (key === "flare" ? 14 : modern(s) ? 6 : 7) + magic,
            "spell",
          );
        }
      } else if (s.classId === "illusion" || s.classId === "noir") {
        hit(
          s,
          e,
          (s.classId === "illusion" ? 18 : 15) +
            magic +
            (modern(s)
              ? s.classId === "noir" && previousAction === "step"
                ? 4
                : 0
              : Math.floor(s.level / 2)),
          "skill",
        );
        if (modern(s) && has(s, "ricochet")) {
          const other = s.enemies.find(
            (v) => v !== e && dist(v, e) <= 2 && canTarget(s, v, 7),
          );
          if (other) hit(s, other, 6, "splash");
        }
      } else if (s.classId === "stunt") {
        s.player.shield = stuntShield(s);
        for (const v of [...s.enemies])
          if (dist(v, s.player) === 1) hit(s, v, stats(s).atk + 5, "skill");
        if (modern(s)) s.primed = 1;
        log(s, `Second Take: +${stuntShield(s)} shield.`, "good");
      } else if (s.classId === "scream") {
        for (const v of [...s.enemies])
          if (canTarget(s, v, 4)) {
            stun(s, v, current(s) ? 3 : 2);
            hit(s, v, 10 + magic, "skill");
          }
        log(s, current(s)&&s.enemies.some(v=>v.boss&&v.stunWard&&!v.stun)?"Final Girl hits; the composed boss resists stun.":"Final Girl: nearby enemies stunned.", "good");
      } else {
        for (const v of s.enemies)
          if (canTarget(s, v, 5)) {
            stun(s, v, current(s) ? 4 : 3);
          }
        s.hp = Math.min(
          s.maxHp,
          s.hp + (modern(s) ? 4 + Math.floor(magic / 2) : 8 + magic),
        );
        log(s, current(s)&&s.enemies.some(v=>v.boss&&v.stunWard&&!v.stun)?"Cut! Reset! Health restored; the composed boss resists stun.":"Cut! Reset! Nearby enemies frozen.", "good");
      }
      if (modern(s)) {
        s.lastCast = spell ? key : "skill";
        if (spell) s.openingCast = true;
        if ((spell && has(s, "quickchange")) || (!spell && has(s, "stunt")))
          s.player.shield = Math.max(s.player.shield, 3);
      }
      used = true;
    }
    if(expedition(s) && ["ascend","descend"].includes(a.type))return travel(s,a.type);
    if (a.type === "descend") {
      if (!s.objects.some((o) => o.type === "exit" && dist(o, s.player) === 0))
        return { ok: false, reason: "Stand on the glowing exit stairs first." };
      if (s.enemies.some((e) => e.boss))
        return {
          ok: false,
          reason: "The boss seals this exit. Defeat it first.",
        };
      if (current(s)) s.sceneResults.push({ floor: s.floor, turns: s.turn - s.floorStart, kills: s.kills - s.floorKills, boss: s.floor % 5 === 0 });
      if (s.floor === 15) {
        s.won = true;
        s.ended = true;
        s.stars += 3;
        log(
          s,
          "THAT’S A WRAP. You saved the Roxy’s final reel. +3 festival stars.",
          "good",
        );
        return { ok: true };
      }
      if (current(s)) { s.floorStart = s.turn; s.floorKills = s.kills; }
      s.floor++;
      s.hp = Math.min(
        s.maxHp,
        s.hp + (modern(s) ? (s.difficulty === "matinee" ? (current(s)?5:8) : 4) : 8),
      );
      if (modern(s)) grantFocus(s, 4);
      else s.mp = s.maxMp;
      generate(s);
      log(
        s,
        modern(s)
          ? `Scene change: +${s.difficulty === "matinee" ? (current(s)?5:8) : 4} health, +4 focus.`
          : "Scene change: +8 health, full focus.",
        "good",
      );
      return { ok: true };
    }
    if (!used) return { ok: false, reason: "Choose an action." };
    if (modern(s) && a.type !== "wait") s.guard = 0;
    if (modern(s)) s.lastAction = actionKind;
    s.turn++;
    if(expedition(s))s.sceneTurns++;
    visible(s);
    enemiesTurn(s,actionKind==="step"?previousPosition:null);
    reinforcementTurn(s);
    if (!s.ended) collect(s);
    levelUp(s);
    if(expedition(s))syncScene(s);
    visible(s);
    return { ok: true };
  }
  // Only room state is cached. RNG, inventory and the hero always travel forward.
  const ROOM_KEYS=["grid","seen","rooms","enemies","objects","entry","sceneTurns","sceneKills","wardUsed","openingCast"];
  function syncScene(s) {
    if(s.sceneResults[s.floor-1])s.sceneResults[s.floor-1]={floor:s.floor,turns:s.sceneTurns,kills:s.sceneKills,boss:s.floor%5===0};
  }
  function roomSnapshot(s) {
    return JSON.parse(JSON.stringify(Object.fromEntries(ROOM_KEYS.map(k=>[k,s[k]]))));
  }
  function arrival(s,p) {
    const q=[p],seen=new Set([index(s,p.x,p.y)]);
    for(let i=0;i<q.length;i++) {
      const v=q[i];
      if(!s.enemies.some(e=>e.x===v.x&&e.y===v.y))return {x:v.x,y:v.y};
      for(const [dx,dy]of [[0,-1],[1,0],[0,1],[-1,0]]){
        const n={x:v.x+dx,y:v.y+dy},k=index(s,n.x,n.y);
        if(walkable(s,n.x,n.y)&&!seen.has(k)){seen.add(k);q.push(n);}
      }
    }
    return {x:p.x,y:p.y};
  }
  function travel(s,direction) {
    const up=direction==="ascend",stairs=up?"upstairs":"exit";
    if(up && s.floor===1)return {ok:false,reason:"This is the first scene."};
    if(!s.objects.some(o=>o.type===stairs&&dist(o,s.player)===0))return {ok:false,reason:`Stand on the ${up?"blue return":"gold exit"} stairs first.`};
    if(!up && s.enemies.some(e=>e.boss))return {ok:false,reason:"The boss seals this exit. Defeat it first."};
    // The departing room gets its normal turn; stairs cannot cancel an imminent hit.
    s.guard=0;s.turn++;s.sceneTurns++;enemiesTurn(s);reinforcementTurn(s);syncScene(s);
    if(s.ended)return {ok:true};
    if(!up && !s.sceneResults[s.floor-1])s.sceneResults.push({floor:s.floor,turns:s.sceneTurns,kills:s.sceneKills,boss:s.floor%5===0});
    if(!up && s.floor===15){
      s.won=true;s.ended=true;s.stars+=3;
      log(s,"THAT’S A WRAP. You saved the Roxy’s final reel. +3 festival stars.","good");return {ok:true};
    }
    const dest=s.floor+(up?-1:1),fresh=dest>s.deepest;
    s.floors.push({floor:s.floor,...roomSnapshot(s)});s.floor=dest;
    s.guard=0;s.primed=0;s.lastAction="";s.lastCast="";
    if(fresh){
      s.deepest=dest;generate(s);
      const heal=s.difficulty==="matinee"?5:4;
      s.hp=Math.min(s.maxHp,s.hp+heal);grantFocus(s,4);
      log(s,`New scene: +${heal} health, +4 focus. Return stairs lead back to scene ${dest-1}.`,"good");
    }else{
      const room=s.floors.find(r=>r.floor===dest);
      Object.assign(s,room);s.floors=s.floors.filter(r=>r.floor!==dest);
      const landing=up?s.objects.find(o=>o.type==="exit"):s.entry;
      Object.assign(s.player,arrival(s,landing));
      log(s,`Returned to scene ${dest}. The set and concession stock are as you left them.`,"scene");
    }
    visible(s);return {ok:true};
  }
  function validShape(s) {
    return !!(
      s &&
      s.version === VERSION &&
      CLASSES.some((c) => c.id === s.classId) &&
      Number.isInteger(s.floor) &&
      s.floor >= 1 &&
      s.floor <= 15 &&
      s.w === W &&
      s.h === H &&
      Array.isArray(s.grid) &&
      s.grid.length === W * H &&
      s.grid.every((v) => v === 0 || v === 1) &&
      Array.isArray(s.seen) &&
      s.seen.length === W * H &&
      s.player &&
      Number.isInteger(s.player.x) &&
      Number.isInteger(s.player.y) &&
      walkable(s, s.player.x, s.player.y) &&
      Number.isFinite(s.hp) &&
      s.hp >= 0 &&
      s.maxHp >= s.hp &&
      Array.isArray(s.enemies) &&
      s.enemies.length <= 60 &&
      s.enemies.every(
        (e) =>
          e &&
          Number.isFinite(e.hp) &&
          Number.isInteger(e.x) &&
          Number.isInteger(e.y) &&
          walkable(s, e.x, e.y),
      ) &&
      Array.isArray(s.objects) &&
      s.objects.length <= 100 &&
      s.objects.every((o) => o && walkable(s, o.x, o.y)) &&
      s.equip &&
      ["weapon", "wardrobe", "charm"].every(
        (k) =>
          s.equip[k] &&
          typeof s.equip[k].name === "string" &&
          Number.isFinite(s.equip[k].power),
      ) &&
      s.talents &&
      ["power", "vitality", "arcana"].every((k) =>
        Number.isFinite(s.talents[k]),
      ) &&
      Array.isArray(s.spells) &&
      s.spells.every((k) => Object.prototype.hasOwnProperty.call(SPELLS,k)) &&
      Array.isArray(s.log) &&
      s.log.length <= 40 &&
      Number.isFinite(s.rng) &&
      Number.isFinite(s.turn) &&
      Number.isFinite(s.mp) &&
      Number.isFinite(s.maxMp) &&
      Number.isFinite(s.atk) &&
      Number.isFinite(s.def) &&
      Number.isFinite(s.gold) &&
      Number.isFinite(s.potions) &&
      Number.isFinite(s.level) &&
      Number.isFinite(s.xp) &&
      Number.isFinite(s.nextXp)
    );
  }
  function valid(s, cached = false) {
    try {
      if (!validShape(s)) return false;
      const num = (v) => Number.isInteger(v) && v >= 0 && v <= 1e10,
        str = (v) => typeof v === "string" && v.length <= 100,
        pos = (p) =>
          p &&
          Number.isInteger(p.x) &&
          Number.isInteger(p.y) &&
          walkable(s, p.x, p.y),
        item = (i) =>
          i &&
          str(i.name) &&
          str(i.rarity) &&
          num(i.power) &&
          (i.effect === undefined || !!itemInfo(i));
      if(s.inventory!==undefined && (!Array.isArray(s.inventory)||s.inventory.length>INVENTORY_LIMIT||!Array.from(s.inventory).every(i=>item(i)&&["weapon","wardrobe","charm"].includes(i.slot)&&(!i.effect||itemInfo(i).slot===i.slot))))return false;
      if(s.practice!==undefined&&typeof s.practice!=="boolean")return false;
      if(s.unscoredKills!==undefined&&(!num(s.unscoredKills)||s.unscoredKills>s.kills))return false;
      if(s.reinforcements!==undefined&&(!Array.isArray(s.reinforcements)||s.reinforcements.length>15||new Set(s.reinforcements.map(c=>c.floor)).size!==s.reinforcements.length||!Array.from(s.reinforcements).every(c=>c&&num(c.floor)&&c.floor>=1&&c.floor<=15&&num(c.turns)&&num(c.next)&&c.next>c.turns&&c.next-c.turns<=30&&num(c.serial))))return false;
      if (s.quickSpell !== undefined && s.quickSpell !== "skill" && !(typeof s.quickSpell === "string" && Object.prototype.hasOwnProperty.call(SPELLS,s.quickSpell) && s.spells.includes(s.quickSpell))) return false;
      if (s.rules !== undefined && s.rules !== 1 && s.rules !== 2 && s.rules !== 3 && s.rules !== 4) return false;
      if (
        modern(s) &&
        (![
          "guard",
          "primed",
          "dodgeTurn",
          "procTurn",
          "healTurn",
          "meleeHits",
          "resupplies",
          "exposed",
        ].every((k) => num(s[k])) ||
          typeof s.wardUsed !== "boolean" ||
          typeof s.openingCast !== "boolean" ||
          ![
            "",
            "step",
            "melee",
            "wait",
            "resupply",
            "buy",
            "gear",
            "potion",
            "skill",
            "spell",
          ].includes(s.lastAction) ||
          !["", "skill", ...Object.keys(SPELLS)].includes(s.lastCast))
      )
        return false;
      if (current(s) && (!num(s.floorStart) || !num(s.floorKills) || !num(s.comboTurn) || s.floorStart>s.turn || s.floorKills>s.kills || !Array.isArray(s.sceneResults) || s.sceneResults.length>15 || !s.sceneResults.every((r,i)=>r.floor===i+1&&num(r.turns)&&num(r.kills)&&typeof r.boss==="boolean"))) return false;
      if (
        !["standard", "matinee", ...(modern(s) ? ["premiere"] : [])].includes(
          s.difficulty,
        ) ||
        !str(s.runId) ||
        typeof s.ended !== "boolean" ||
        typeof s.won !== "boolean" ||
        !num(s.player.shield) ||
        !s.seen.every((v) => v === 0 || v === 1) ||
        !Array.isArray(s.rooms) ||
        s.rooms.length > 15
      )
        return false;
      if (
        ![
          "hp",
          "maxHp",
          "mp",
          "maxMp",
          "atk",
          "def",
          "gold",
          "potions",
          "level",
          "xp",
          "nextXp",
          "turn",
          "rng",
          "seed",
          "kills",
          "bosses",
          "stars",
        ].every((k) => num(s[k])) ||
        s.mp > s.maxMp ||
        s.level < 1 ||
        s.nextXp < 1
      )
        return false;
      if (
        !Object.values(s.equip).every(item) ||
        !["weapon", "wardrobe", "charm"].every(
          (slot) =>
            !s.equip[slot].effect || itemInfo(s.equip[slot]).slot === slot,
        ) ||
        !["power", "vitality", "arcana"].every((k) => num(s.talents[k]))
      )
        return false;
      if (
        !s.enemies.every(
          (e) =>
            str(e.id) &&
            str(e.name) &&
            (ENEMIES[e.kind] || e.kind === "boss") &&
            ["hp", "maxHp", "atk", "range", "xp", "stun", "phase"].every((k) =>
              num(e[k]),
            ) &&
            e.hp <= e.maxHp &&
            typeof e.boss === "boolean" &&
            typeof e.alert === "boolean" &&
            (e.elite === undefined || (current(s) && ["projector","slasher"].includes(e.elite) && num(e.cooldown) && e.cooldown<=2 && !e.boss)) &&
            (e.tempo === undefined || (current(s) && ["runner","duelist"].includes(e.tempo) && !e.elite && !e.boss && e.range===1)) &&
            (e.stunWard === undefined || (current(s) && e.boss && typeof e.stunWard==="boolean")) &&
            (e.reinforcement === undefined || (typeof e.reinforcement==="boolean"&&!e.boss&&!e.summoned&&!e.elite&&!e.tempo)) &&
            (!e.intent ||
              (str(e.intent.label) &&
                Array.isArray(e.intent.tiles) &&
                e.intent.tiles.length <= 25 &&
                (e.intent.delay === undefined ||
                  (num(e.intent.delay) && e.intent.delay <= 2)) &&
                e.intent.tiles.every(pos))),
        )
      )
        return false;
      if (
        !s.objects.every((o) =>
          ["exit", "chest", "gold", "potion", "fountain", "book", "equipment", ...(current(s)?["concession"]:[]), ...(expedition(s)?["upstairs"]:[])].includes(
            o.type,
          ),
        ) ||
        !s.log.every(
          (l) =>
            l &&
            typeof l.text === "string" &&
            l.text.length <= 600 &&
            ["info", "good", "danger", "scene"].includes(l.type) &&
            num(l.turn),
        )
      )
        return false;
      if (!s.objects.every(o=>o.type!=="equipment" || (item(o.item)&&["weapon","wardrobe","charm"].includes(o.item.slot)&&(!o.item.effect||itemInfo(o.item).slot===o.item.slot)))) return false;
      if (!s.objects.every(o=>o.type!=="concession" || (Array.isArray(o.sold)&&o.sold.length<=4&&new Set(o.sold).size===o.sold.length&&o.sold.every(k=>["tonic","soda","meal","prop"].includes(k))&&item(o.item)&&["weapon","wardrobe","charm"].includes(o.item.slot)&&(!o.item.effect||itemInfo(o.item).slot===o.item.slot)))) return false;
      if(expedition(s)) {
        if(!pos(s.entry)||!num(s.sceneTurns)||!num(s.sceneKills)||!num(s.deepest)||s.deepest<1||s.deepest>15||s.floor>s.deepest)return false;
        if(s.objects.filter(o=>o.type==="exit").length!==1 || s.objects.filter(o=>o.type==="upstairs").length!==(s.floor>1?1:0) || (s.floor>1&&!s.objects.some(o=>o.type==="upstairs"&&dist(o,s.entry)===0)))return false;
        if(!cached){
          if(!Array.isArray(s.floors)||s.floors.length!==s.deepest-1||s.sceneResults.length!==(s.won?15:s.deepest-1))return false;
          let turns=s.sceneTurns,kills=s.sceneKills;
          for(let f=1;f<=s.deepest;f++){
            const room=f===s.floor?s:s.floors.find(r=>r.floor===f);if(!room)return false;
            if(f!==s.floor){
              if(Object.keys(room).length!==ROOM_KEYS.length+1||!ROOM_KEYS.every(k=>Object.prototype.hasOwnProperty.call(room,k))||!valid({...s,...room,floor:f,player:{...room.entry,shield:0}},true))return false;
              turns+=room.sceneTurns;kills+=room.sceneKills;
            }
            const r=s.sceneResults[f-1];
            if(r&&(r.turns!==room.sceneTurns||r.kills!==room.sceneKills||r.boss!==(f%5===0)))return false;
          }
          if(turns!==s.turn||kills!==s.kills)return false;
        }
      }
      return (
        !s.pending ||
        s.pending.type === "talent" ||
        (s.pending.type === "loot" &&
          ["weapon", "wardrobe", "charm"].includes(s.pending.item?.slot) &&
          item(s.pending.item) &&
          (!s.pending.item.effect ||
            itemInfo(s.pending.item).slot === s.pending.item.slot))
      );
    } catch {
      return false;
    }
  }
  function classInfo(s) {
    const c = CLASSES.find(c=>c.id===s.classId);
    if(current(s) && s.classId === "director") return {...c,description:"Freeze nearby foes for three follow-up moves and restore health. Boss stuns are brief."};
    if(current(s) && s.classId === "stunt") return {...c,description:`Hit every adjacent enemy and gain ${stuntShield(s)} shield (6 base, +1 every three levels gained, up to 9). Prime your next melee hit for +3 damage.`};
    return current(s) && s.classId === "scream" ? { ...c, cost:4, description:"Scream damages and stuns foes within 4 tiles. Melee stunned foes to recover focus. Get adjacent before screaming at a boss." } : c;
  }
  function passiveInfo(s) {
    const p = PASSIVES[s.classId];
    if (!current(s)) return p;
    if (s.classId === "director") return {name:p.name,text:"Damaging a stunned foe restores 2 focus, once per action. Use control, then follow up."};
    if (s.classId === "illusion") return {name:p.name,text:"Alternate learned spells and Practical Magic for +5 damage. A learned spell after Practical Magic costs 1 less focus."};
    if (s.classId === "stunt") return {name:p.name,text:`Second Take grants ${stuntShield(s)} shield (6 base, +1 every three levels gained, up to 9) and primes your next melee hit for +3 damage.`};
    if (s.classId === "scream") return {name:p.name,text:`Melee stunned foes for +4 damage, +${expedition(s)&&s.difficulty!=="premiere"?3:2} focus and +1 health, once per action. Against bosses, get adjacent before screaming: their stun allows one follow-up.`};
    if (s.classId === "noir") return {name:p.name,text:"Move, then Deadeye: +4 damage, 1 less focus and ignores armor. Alternate steps and shots."};
    return p;
  }
  function shopOffers(s, shop) {
    return [
      {id:"tonic",name:"Two-tonic first-aid pack",text:"Take two tonics for later.",price:40+s.floor},
      {id:"soda",name:"Ghostlight soda",text:"Recover 8 focus now.",price:24+s.floor},
      {id:"meal",name:"Midnight popcorn combo",text:"Recover 18 health and 4 focus now.",price:30+s.floor},
      {id:"prop",name:shop.item.name,text:"A studio prop. Compare before equipping.",price:65+s.floor*3,item:shop.item},
    ].map(o=>({...o,sold:o.id==="prop"&&shop.sold.includes(o.id)}));
  }
  const scoreMultiplier = mode => ({matinee:1,standard:2,premiere:3.5}[mode]||1);
  function migrateScores(p){
    const upgrade=r=>r.scoringVersion===2?{...r}:{...r,score:Math.round(r.score*scoreMultiplier(r.difficulty)),scoringVersion:2};
    const meta={...p.meta};
    for(const key of ["records","recentRuns"])if(meta[key])meta[key]=meta[key].map(upgrade);
    if(meta.classStats&&meta.scoringVersion!==2)meta.classStats=Object.fromEntries(Object.entries(meta.classStats).map(([key,r])=>[key,{...r,bestScore:Math.round(r.bestScore*scoreMultiplier(key.split(":")[1]))}]));
    meta.scoringVersion=2;return {...p,meta};
  }
  function score(s) {
    const scenes = current(s) ? s.sceneResults : [];
    const base=(s.kills-(s.unscoredKills||0))*100+s.bosses*750+(current(s)?scenes.length:s.won?15:s.floor-1)*400+scenes.reduce((n,r)=>n+Math.max(0,180-r.turns)*8,0)+(s.won?5000:0);
    return Math.round(base*scoreMultiplier(s.difficulty));
  }
  function scoreRecord(s){
    if(!s?.ended)return null;
    return {runId:s.runId,classId:s.classId,difficulty:s.difficulty,score:score(s),scoringVersion:2,kills:s.kills,turns:s.turn,floor:s.deepest||s.floor,cleared:current(s)?s.sceneResults.length:s.won?15:s.floor-1,won:s.won,...(s.practice?{practice:true}:{})};
  }
  // Private UI calls this after an owner permission request; original state stays intact.
  function warpForTesting(s,floor,permit,prepared=false){
    if(!valid(s)||!Number.isInteger(floor)||floor<1||floor>15||permit?.allowed!==true||permit.floor!==floor||permit.runId!==s.runId)return {ok:false,reason:"Testing permission or destination is invalid."};
    const seed=(s.rng^Math.imul(floor,2654435761)^s.turn)>>>0,test=create(s.classId,seed,s.difficulty,4);
    for(const key of ["level","xp","nextXp","maxHp","maxMp","atk","def","equip","inventory","talents","spells","quickSpell","gold","potions"])if(s[key]!==undefined)test[key]=JSON.parse(JSON.stringify(s[key]));
    test.practice=true;test.runId="test-"+test.runId;
    if(prepared){
      const caster=["illusion","scream","director"].includes(s.classId),level=Math.max(1,rewardCap(floor)-1);
      while(test.level<level){test.level++;test.maxHp+=3;test.maxMp++;test.nextXp=Math.round(test.nextXp*1.35);if(test.level%3===0)test.atk++;
        const talent=test.level%3===0?"vitality":caster?"arcana":"power";test.talents[talent]++;if(talent==="vitality")test.maxHp+=6;if(talent==="arcana")test.maxMp+=2;
      }
      const kit={stunt:["breakaway","stunt","rhythm"],illusion:["arc","quickchange","moonstone"],noir:["ricochet","trench","directors"],scream:["echo","stunt","rhythm"],director:["echo","quickchange","directors"]}[s.classId];
      for(const effect of kit){const item=ITEMS.find(i=>i.effect===effect);test.equip[item.slot]={name:item.name,effect,power:Math.max(1,Math.ceil(floor/3)),rarity:"Test prop"};}
      test.spells=Object.keys(SPELLS);test.potions=Math.max(3,test.potions);test.xp=0;
    }
    test.hp=test.maxHp;test.mp=test.maxMp;test.deepest=floor;test.floors=[];test.sceneResults=[];
    for(let f=1;f<=floor;f++){test.floor=f;generate(test);if(f<floor){test.floors.push({floor:f,...roomSnapshot(test)});test.sceneResults.push({floor:f,turns:0,kills:0,boss:f%5===0});}}
    test.log=[];log(test,`TEST TAKE · Warped to scene ${floor}. Normal progress is backed up; test scores do not enter high scores.`,"scene");
    return {ok:true,run:test};
  }
  const kitStock = s => modern(s) ? (s.difficulty === "matinee" && !current(s) ? 2 : 1) : Infinity;
  const api = {
    INVENTORY_LIMIT, inventorySafe, sellValue, shopFloor, atShop, kitStock, current, expedition, classInfo, passiveInfo, shopOffers, score, scoreRecord, scoreMultiplier, migrateScores, stuntShield, rewardCap, rewardBudget, warpForTesting,
    VERSION,
    modern,
    ITEMS,
    PASSIVES,
    itemInfo,
    castCost,
    potionHeal,
    kitCost,
    armorDamage,
    spellText,
    W,
    H,
    CLASSES,
    SPELLS,
    BIOMES,
    ENEMIES,
    create,
    act,
    stats,
    visible,
    walkable,
    line,
    path,
    dist,
    index,
    biome,
    valid,
    generate,
    loot,
  };
  if (typeof module !== "undefined" && module.exports) module.exports = api;
  else root.FinalCut = api;
})(typeof window !== "undefined" ? window : globalThis);
