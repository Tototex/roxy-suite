(async function () {
  "use strict";
  const E = window.FinalCut,
    A = window.FinalCutArt,
    config = window.ROXY_FINAL_CUT || {},
    app = document.getElementById("app");
  const esc = (v) =>
    String(v ?? "").replace(
      /[&<>"']/g,
      (c) =>
        ({
          "&": "&amp;",
          "<": "&lt;",
          ">": "&gt;",
          '"': "&quot;",
          "'": "&#39;",
        })[c],
    );
  const $ = (s) => document.querySelector(s),
    $$ = (s) => [...document.querySelectorAll(s)];
  const storageKey = `roxy-final-cut-v1-${config.userId || "guest"}`;
  let profile = {
      version: 1,
      run: null,
      meta: { runs: 0, bestFloor: 0, victories: 0, stars: 0, recorded: [] },
      settings: { sound: true, music: true },
    },
    revision = 0,
    dirty = false,
    cloudBusy = false,
    conflict = false,
    saveTimer,
    saveText = config.userId
      ? "Connecting to your account…"
      : "Guest · saves on this device",
    screen = "home",
    selected = "stunt",
    difficulty = "standard",
    target = null,
    armed = null,
    notice = "",
    modal = null,
    frame = 0,
    lastFocus = null,
    audio,
    walkToken = 0, lastHeldMove = 0, testingEnabled=!!config.testingEnabled, testingBusy=false;
  const music = window.FinalCutMusic.create(window.AudioContext || window.webkitAudioContext);
  function cancelWalk() {
    walkToken++;
  }
  function audioDefaults(p) {
    return E.migrateScores({ ...p, settings: { sound: true, music: true, ...p.settings } });
  }
  function validProfile(p) {
    return (
      p &&
      p.version === 1 &&
      (p.run === null || E.valid(p.run)) &&
      p.meta &&
      ["runs", "bestFloor", "victories", "stars"].every(
        (k) =>
          Number.isInteger(p.meta[k]) && p.meta[k] >= 0 && p.meta[k] <= 1e8,
      ) &&
      Array.isArray(p.meta.recorded) &&
      p.meta.recorded.length <= 40 &&
      p.meta.recorded.every(
        (id) => typeof id === "string" && id.length <= 100,
      ) &&
      p.settings &&
      typeof p.settings.sound === "boolean" &&
      (p.settings.music === undefined || typeof p.settings.music === "boolean") &&
      (p.meta.recentRuns === undefined || (Array.isArray(p.meta.recentRuns)&&p.meta.recentRuns.length<=20&&p.meta.recentRuns.every(validRecord))) &&
      (p.meta.records === undefined || (Array.isArray(p.meta.records) && p.meta.records.length<=30 && p.meta.records.every(validRecord))) &&
      (p.meta.classStats === undefined || (p.meta.classStats && typeof p.meta.classStats==="object" && !Array.isArray(p.meta.classStats) && Object.keys(p.meta.classStats).length<=15 && Object.entries(p.meta.classStats).every(([k,v])=>E.CLASSES.some(c=>["matinee","standard","premiere"].some(d=>k===c.id+":"+d)) && v && ["runs","wins","bestFloor","bestCleared","bestScore","fastestWin"].every(x=>Number.isInteger(v[x])&&v[x]>=0&&v[x]<=(x==="bestScore"?3.5e8:1e8)))))
    );
  }
  function validRecord(r) {
    return r && typeof r.runId==="string" && r.runId.length<=100 && E.CLASSES.some(c=>c.id===r.classId) && ["matinee","standard","premiere"].includes(r.difficulty) && ["score","kills","turns","floor","cleared"].every(k=>Number.isInteger(r[k])&&r[k]>=0&&r[k]<=(k==="score"?3.5e8:1e8)) && r.floor<=15 && r.cleared<=15 && typeof r.won==="boolean" && (r.practice===undefined||typeof r.practice==="boolean") && (r.scoringVersion===undefined||r.scoringVersion===2);
  }
  function classRecord(s) {
    profile.meta.classStats ||= {};
    return profile.meta.classStats[s.classId+":"+s.difficulty] ||= {runs:0,wins:0,bestFloor:0,bestCleared:0,bestScore:0,fastestWin:0};
  }
  function progressRecord(s) {
    if(s.practice)return;
    const r=classRecord(s);
    r.bestFloor=Math.max(r.bestFloor,s.deepest||s.floor);
    r.bestCleared=Math.max(r.bestCleared,E.current(s)?s.sceneResults.length:s.won?15:s.floor-1);
  }
  function localWrite() {
    try {
      localStorage.setItem(
        storageKey,
        JSON.stringify({ payload: profile, revision, dirty }),
      );
      return true;
    } catch {
      saveText = "Device storage unavailable · export a backup";
      return false;
    }
  }
  function readLocal() {
    try {
      const saved = JSON.parse(localStorage.getItem(storageKey));
      if (saved && validProfile(saved.payload)) {
        profile = audioDefaults(saved.payload);
        revision = Number.isInteger(saved.revision) ? saved.revision : 0;
        dirty = !!saved.dirty;
      }
    } catch {
      /* A broken browser save never prevents a fresh take. */
    }
  }
  function saveLabel() {
    const el = $("#save-status");
    if (el) {
      el.textContent = saveText;
      el.classList.toggle(
        "error",
        /offline|unavailable|expired|conflict|failed|full/i.test(saveText),
      );
    }
  }
  async function api(method, body) {
    const r = await fetch(config.restUrl, {
      method,
      headers: {
        "Content-Type": "application/json",
        "X-WP-Nonce": config.nonce,
      },
      credentials: "same-origin",
      cache: "no-store",
      ...(body ? { body: JSON.stringify(body) } : {}),
    });
    let data;
    try {
      data = await r.json();
    } catch {
      throw new Error("Save service unavailable");
    }
    if (!r.ok) {
      const err = new Error(data.message || data.error || "Save failed");
      err.status = r.status;
      throw err;
    }
    return data;
  }
  async function push() {
    clearTimeout(saveTimer);
    if (!config.userId || !dirty || cloudBusy || conflict) return;
    cloudBusy = true;
    const snapshot = JSON.stringify(profile);
    saveText = "Saving to your Roxy account…";
    saveLabel();
    try {
      const data = await api("POST", {
        revision,
        payload: JSON.parse(snapshot),
      });
      revision = data.revision;
      dirty = JSON.stringify(profile) !== snapshot;
      saveText = dirty ? "Saving latest turn…" : "Saved to your Roxy account";
      localWrite();
    } catch (err) {
      if (err.status === 409) {
        conflict = true;
        saveText = "Save conflict · choose which take to keep";
      } else
        saveText =
          err.status === 401 || err.status === 403
            ? "Login expired · device backup kept"
            : "Cloud save unavailable · device backup kept; retry Save";
    } finally {
      cloudBusy = false;
      saveLabel();
      if (dirty && !conflict && saveText === "Saving latest turn…")
        saveTimer = setTimeout(push, 300);
    }
  }
  function save() {
    dirty = !!config.userId;
    const ok = localWrite();
    if (!config.userId && ok) saveText = "Guest · saved on this device";
    saveLabel();
    if (config.userId && !conflict) {
      clearTimeout(saveTimer);
      saveTimer = setTimeout(push, 750);
    }
  }
  function archiveRun() {
    profile=E.migrateScores(profile);
    const s=profile.run,entry=E.scoreRecord(s);
    if(!entry)return false;
    const recorded=profile.meta.recorded.includes(s.runId);
    if(recorded&&(profile.meta.recentRuns||[]).some(r=>r.runId===s.runId))return false;
    if(entry.practice){
      profile.meta.recentRuns=[entry,...(profile.meta.recentRuns||[]).filter(r=>r.runId!==s.runId)].slice(0,20);
      if(!recorded){profile.meta.recorded.push(s.runId);profile.meta.recorded=profile.meta.recorded.slice(-40);}
      return true;
    }
    progressRecord(s);
    const cr=classRecord(s);cr.bestScore=Math.max(cr.bestScore,entry.score);
    if(s.won)cr.fastestWin=cr.fastestWin?Math.min(cr.fastestWin,s.turn):s.turn;
    const records=[...(profile.meta.records||[]).filter(r=>r.runId!==s.runId),entry];
    profile.meta.records=["matinee","standard","premiere"].flatMap(d=>records.filter(r=>r.difficulty===d).sort((a,b)=>b.score-a.score||a.turns-b.turns).slice(0,10));
    profile.meta.recentRuns=[entry,...(profile.meta.recentRuns||[]).filter(r=>r.runId!==s.runId)].slice(0,20);
    if(!recorded){
      cr.runs++;cr.wins+=s.won?1:0;profile.meta.runs++;profile.meta.victories+=s.won?1:0;profile.meta.stars+=s.stars;
      profile.meta.recorded.push(s.runId);profile.meta.recorded=profile.meta.recorded.slice(-40);
    }
    profile.meta.bestFloor=Math.max(profile.meta.bestFloor,s.deepest||s.floor);
    return true;
  }

  readLocal();
  app.innerHTML = '<div class="loading">Threading the projector…</div>';
  if (config.userId) {
    try {
      const remote = await api("GET");
      if (remote.payload && validProfile(remote.payload)) {
        if (dirty && revision !== remote.revision) {
          conflict = true;
          saveText = "Different account save found · open Save to choose";
        } else if (!dirty) {
          profile = audioDefaults(remote.payload);
          revision = remote.revision;
          saveText = "Account save loaded";
          localWrite();
        } else saveText = "Device backup restored · syncing…";
      } else if (remote.payload) {
        conflict = true;
        saveText =
          "Account save needs a newer game version · device backup kept";
      } else {
        revision = remote.revision;
        saveText = "Account connected · ready for a new take";
      }
    } catch {
      saveText = "Account unavailable · device backup kept";
    }
  }
  function header() {
    return `<header class="topbar"><a class="brand" href="${esc(config.arcadeUrl || "#")}" id="brand">ROXY<span>THE ARCADE</span></a><nav class="toplinks" aria-label="Game navigation"><span class="pill">PROTOTYPE 0.15</span><button class="textbutton" id="music" aria-pressed="${!!profile.settings.music}">Music ${profile.settings.music ? "on" : "off"}</button><button class="textbutton" id="records">Records</button><button class="textbutton" id="help">How to play</button>${config.canTest?`<button class="textbutton" id="testing-tools">Testing ${testingEnabled?"on":"off"}</button>`:""}<button class="textbutton" id="save-menu">Save${conflict ? " !" : ""}</button></nav></header>`;
  }
  function footer() {
    return `<footer class="footer"><span>AN ORIGINAL ROXY ARCADE GAME &nbsp; / &nbsp; NO PURCHASES. JUST ONE MORE TAKE.</span><span class="save-indicator" role="status" id="save-status">${esc(saveText)}</span></footer>`;
  }
  function portrait(kind, id, size = 64) {
    return `<canvas class="portrait" id="${id}" width="${size}" height="${size}" aria-hidden="true" data-portrait="${kind}"></canvas>`;
  }
  function effectText(item) {
    const info = E.itemInfo(item);
    return info
      ? `<span class="effect-text">${info.effect==="ricochet"?"":"Any class: "}${esc(info.text)}</span>`
      : '<span class="effect-text muted">Simple stat bonus.</span>';
  }
  function buildStatus(s) {
    if (!E.modern(s))
      return '<div class="classic-note">Classic take · original balance. Start a new take for the new rules and equipment.</div>';
    const p = E.passiveInfo(s);
    return `${!E.current(s)?'<div class="classic-note">0.2 take · earlier balance. Start a new take for 0.3 encounters and scoring.</div>':""}<div class="class-passive"><b>${esc(p.name)}</b> ${esc(p.text)}</div><div class="build-status">${s.primed ? `COMEBACK PRIMED · +${E.current(s)?3:4} NEXT MELEE` : ""}${s.lastAction === "step" && s.classId === "noir" ? "DEADEYE READY · +4 DAMAGE" : ""}${s.exposed > s.turn ? "EXPOSED · −2 ARMOR" : ""}${s.guard ? "GUARDED LAST TURN" : ""}</div>`;
  }
  function drawPortraits() {
    for (const c of $$("[data-portrait]")) {
      const ctx = c.getContext("2d");
      ctx.imageSmoothingEnabled = false;
      A.sprite(ctx, c.dataset.portrait, 0, 0, c.width, 1);
    }
  }
  function renderHome() {
    cancelWalk();
    screen = "home";
    const m = profile.meta,
      r = profile.run;
    app.innerHTML = `<div class="shell">${header()}<main><section class="hero"><div class="hero-copy"><div class="eyebrow">A DUNGEON CRAWLER IN FIFTEEN SCENES</div><h1>FINAL<br><em>CUT.</em></h1><h2>The Midnight Lot</h2><p class="intro">The last screening never ended.<br>Descend into a haunted Hollywood backlot, steal the spotlight, and bring the final reel home.</p><div class="hero-buttons">${r ? `<button class="primary" id="continue">${r.ended ? "View last take" : "Continue your take"} <span aria-hidden="true">↗</span></button>` : ""}<button class="${r ? "" : "primary"}" id="hero-start">${r ? "Cast a new take" : "Enter the backlot"} <span aria-hidden="true">→</span></button></div><div class="subnote">${r && !E.expedition(r) ? "Earlier take · start a new take for persistent floors, return stairs and new class balance." : ""} ${r && !r.ended ? `${esc(E.CLASSES.find((c) => c.id === r.classId).name)} · Scene ${r.floor} · Level ${r.level}` : "Free to play. Turn-based. Your progress saves as you go."}</div><div class="hero-specs"><span>5 DISTINCT CLASSES</span><span>15 FLOORS / 3 BOSSES</span><span>DESKTOP + TOUCH</span></div></div><div class="hero-art"><canvas id="poster" aria-label="Original pixel art of five heroes outside a haunted Roxy movie theater at midnight"></canvas><div class="art-caption"><span>THE LOT IS CLOSED. THE SHOW ISN’T.</span><span>EST. MIDNIGHT</span></div></div></section><section id="casting"><div class="section-head"><div><div class="eyebrow">01 / CASTING CALL</div><h2>Choose your leading role.</h2></div><span class="muted">One life. A different script every run. Arrows choose a class; Enter confirms.</span></div><div class="cast" role="group" aria-label="Choose a class">${E.CLASSES.map((base) => { const c=E.classInfo({classId:base.id,rules:4}); return `<button class="class-card ${selected === c.id ? "active" : ""}" data-class="${c.id}" aria-pressed="${selected === c.id}">${portrait(c.id, `portrait-${c.id}`)}<span class="role">${esc(c.role)}</span><h3>${esc(c.name)}</h3><p>${esc(c.description)}</p><span class="class-stat">${c.hp} HP &nbsp; ${c.mp} FOCUS &nbsp; ${c.atk} ATK</span></button>`; }).join("")}</div><div class="selection-footer"><div><div class="difficulty"><label for="difficulty">Screening</label><select id="difficulty"><option value="standard" ${difficulty === "standard" ? "selected" : ""}>Midnight · medium · 2× score</option><option value="matinee" ${difficulty === "matinee" ? "selected" : ""}>Matinee · easy · 1× score</option><option value="premiere" ${difficulty === "premiere" ? "selected" : ""}>Premiere · hard · 3.5× score</option></select></div><div class="subnote">Midnight rewards careful play. Matinee: +6 health, −1 incoming damage, more recovery. Premiere: stronger foes and tighter supplies.</div></div><button class="primary" id="new-run">Roll camera · ${esc(E.CLASSES.find((c) => c.id === selected).name)} →</button></div></section>${m.runs ? `<section class="history-stats" aria-label="Festival history"><div><strong>${m.runs}</strong><small>COMPLETED TAKES</small></div><div><strong>${m.bestFloor}</strong><small>DEEPEST SCENE</small></div><div><strong>${m.victories}</strong><small>FINAL REELS SAVED</small></div><div><strong>${m.stars} ✦</strong><small>FESTIVAL STARS</small></div></section>` : ""}</main>${footer()}</div>`;
    A.poster($("#poster"));
    drawPortraits();
    common();
    $$("[data-class]").forEach(
      (b) =>
        (b.onclick = () => {
          selected = b.dataset.class;
          $$("[data-class]").forEach((el) => {
            el.classList.toggle("active", el === b);
            el.setAttribute("aria-pressed", String(el === b));
          });
          $("#new-run").textContent =
            `Roll camera · ${E.CLASSES.find((c) => c.id === selected).name} →`;
        }),
    );
    $("#difficulty").onchange = (e) => (difficulty = e.target.value);
    $("#new-run").onclick = start;
    $("#hero-start").onclick = () => {
      $("#casting").scrollIntoView({
        behavior: matchMedia("(prefers-reduced-motion: reduce)").matches
          ? "instant"
          : "smooth",
      });
      $("[data-class].active").focus({ preventScroll: true });
    };
    if ($("#continue"))
      $("#continue").onclick = () => {
        renderGame();
        $("#dungeon")?.focus({preventScroll:true});
        showPending();
      };
    saveLabel();
    ($("#continue") || $("#hero-start")).focus({preventScroll:true});
  }
  function start() {
    if(archiveRun())save();
    if (profile.run && !profile.run.ended) {
      openModal(
        "A new take?",
        `<p>Your current scene will be replaced. Export it from Save if you want to keep a separate backup.</p>`,
        [
          {
            label: "Keep playing",
            action: () => {
              closeModal();
              renderGame();
            },
          },
          {
            label: "Start new take",
            primary: true,
            action: () => {
              closeModal();
              newRun();
            },
          },
        ],
      );
      return;
    }
    newRun();
  }
  function newRun() {
    combatEffects=[];
    profile.run = E.create(
      selected,
      crypto.getRandomValues(new Uint32Array(1))[0],
      difficulty,
    );
    progressRecord(profile.run);
    target = null;
    armed = null;
    notice =
      "Find prop trunks, learn spells, and reach the glowing exit. Red tiles show attack windups. Large boss attacks allow two moves.";
    save();
    renderGame();
    $("#dungeon").focus({ preventScroll: true });
  }
  function common() {
    $("#help").onclick = help;
    $("#records").onclick = () => recordsMenu();
    $("#music").onclick = async () => {
      profile.settings.music=!profile.settings.music;
      await music.setEnabled(profile.settings.music); save();
      if(profile.settings.music && !music.status().playing)toast("Music is unavailable in this browser. Your preference is kept.");
      $("#music").title=music.status().playing?"Original chip-noir score is playing.":"Music is silent.";
      $("#music").textContent=`Music ${profile.settings.music?"on":"off"}`;
      $("#music").setAttribute("aria-pressed",String(profile.settings.music));
    };
    $("#save-menu").onclick = saveMenu;
    if($("#testing-tools"))$("#testing-tools").onclick=testingMenu;
    $("#brand").onclick = (e) => {
      if (config.arcadeUrl) return;
      e.preventDefault();
      renderHome();
    };
  }
  function renderGame() {
    screen = "game";
    const s = profile.run;
    if (!s) {
      renderHome();
      return;
    }
    const c = E.classInfo(s),
      stats = E.stats(s),
      upstairs = s.objects.some(o=>o.type==="upstairs"&&E.dist(o,s.player)===0),
      quick = quickChoice(s),
      v = E.visible(s),
      foes = s.enemies.filter((e) => v.has(E.index(s, e.x, e.y)));
    if (!foes.some((e) => e.id === target)) target = foes[0]?.id || null;
    app.innerHTML = `<div class="shell">${header()}<main><div class="gamebar"><div><div class="eyebrow">${s.practice?"TEST TAKE / HIGH SCORES DISABLED":"FINAL CUT / THE MIDNIGHT LOT"}</div><h2>${esc(E.biome(s).name)}</h2></div><div class="game-actions"><button id="home">Lobby</button><button id="sound" aria-pressed="${profile.settings.sound}">Sound ${profile.settings.sound ? "on" : "off"}</button><button id="inventory">Inventory · I</button><button id="spells">Spellbook</button><button id="kit" ${atConcession(s)?"":"disabled"} title="Stand at a concession counter to shop.">Concessions</button><button id="game-menu">Menu · Esc</button></div></div><div class="game-layout"><section aria-label="Dungeon and controls"><div class="vitals"><div><div class="bar-label"><span>HEALTH ${s.player.shield ? ` / +${s.player.shield} SHIELD` : ""}</span><span>${s.hp} / ${s.maxHp}</span></div><div class="bar"><span style="width:${Math.max(0, Math.min(100, (s.hp / s.maxHp) * 100))}%"></span></div></div><div class="focus"><div class="bar-label"><span>FOCUS</span><span>${s.mp} / ${s.maxMp}</span></div><div class="bar"><span style="width:${(s.mp / s.maxMp) * 100}%"></span></div></div><div class="stat-summary"><span>⚔ ${stats.atk} ATK</span><span title="${E.modern(s) ? "Armor has diminishing returns; it cannot make you immune." : "Classic armor"}">◈ ${stats.def} ARM${E.modern(s) ? ` · ${Math.round((stats.def / (10 + stats.def)) * 100)}%` : ""}</span><span>${s.gold} GOLD</span><span>${E.score(s).toLocaleString()} PTS · ${E.scoreMultiplier(s.difficulty)}×</span></div></div><div class="stage"><div class="stage-head"><span><span class="eyebrow">SCENE</span> &nbsp; <b>${String(s.floor).padStart(2, "0")}</b> / 15</span><div class="scene-progress" aria-label="Floor ${s.floor} of 15">${Array.from({ length: 15 }, (_, i) => `<i class="${(E.current(s)?i<s.sceneResults.length:i+1<s.floor) ? "done" : i + 1 === s.floor ? "current" : ""} ${(i + 1) % 5 === 0 ? "boss" : ""}"></i>`).join("")}</div><span>${s.difficulty === "matinee" ? "MATINEE" : s.difficulty === "premiere" ? "PREMIERE" : "MIDNIGHT"}</span></div><canvas id="dungeon" tabindex="0" role="img" aria-label="Dungeon map. Move using arrows or WASD. E retrieves dropped gear or uses stairs (blue up / gold down), tap Q to cast, hold Q to choose a spell, Escape for menus, H for heal, space to ${E.modern(s) ? "guard" : "wait"}. Red outlined tiles show threatened attacks.${E.modern(s) ? " Large boss attacks give two turns." : " Classic attacks give one turn."}"></canvas><div class="stage-caption"><span>✦ YOU &nbsp; <span style="color:#de8295">▧ ATTACK WINDUP</span> &nbsp; <span style="color:#e0bc78">▥ DOWN</span> &nbsp; <span style="color:#8dd8e8">▥ UP</span></span><span>TURN ${s.turn}</span></div></div><div class="actionbar"><button id="skill" class="${armed === "skill" ? "armed" : ""}" ${s.ended ? "disabled" : ""}><kbd>Q</kbd><b>${esc(quick.name)}</b><small>${quick.cost} focus · hold Q to change</small></button><button id="heal" ${s.ended ? "disabled" : ""}><kbd>H</kbd><b>Healing tonic ×${s.potions}</b><small>Restore ${E.potionHeal(s)} health</small></button><button id="wait" ${s.ended ? "disabled" : ""}><kbd>SPACE</kbd><b>${E.modern(s) ? "Guard" : "Wait a beat"}</b><small>${E.modern(s) ? "45% less incoming damage" : "Recover 1 focus"}</small></button><button id="descend" ${s.ended ? "disabled" : ""}><kbd>E</kbd><b>${s.objects.some(o=>o.type==="equipment"&&E.dist(o,s.player)===0)?"Pick up gear":upstairs?"Previous scene":s.floor === 15 ? "Save the reel" : "Next scene"}</b><small>${s.objects.some(o=>o.type==="equipment"&&E.dist(o,s.player)===0)?"Equipment on this tile":`Use on ${upstairs?"blue return":"gold exit"} stairs`}</small></button></div><div class="notice" role="status" aria-live="polite" id="notice">${esc([notice,bossCue(s)].filter(Boolean).join(" · "))}</div><div class="mobile-row"><div class="dpad" aria-label="Movement"><button data-dir="up" aria-label="Move up">↑</button><button data-dir="left" aria-label="Move left">←</button><button data-dir="down" aria-label="Move down">↓</button><button data-dir="right" aria-label="Move right">→</button></div><p class="mobile-help">Tap explored floor to walk.<br>Enemies act for every step.<br>The world waits for you.</p></div></section><aside class="sidebar"><div class="side-card"><div class="identity">${portrait(s.classId, "hero-portrait")}<div><h3>${esc(c.name)}</h3><small>Level ${s.level} · ${s.kills} foes defeated</small></div></div>${buildStatus(s)}<p class="grind-status">${s.practice?"TEST TAKE · High scores disabled.<br>":""}RECOVERY · +1 HP / 8 turns · +1 focus / 6 turns<br>${E.rewardBudget(s)>0?`Foe rewards stop at level ${E.rewardCap(s.floor)} on this floor.`:`GRIND LIMIT · Level ${E.rewardCap(s.floor)} reached. Normal foes give no XP, gold, loot or kill points.`}</p><div class="xp" style="margin-top:14px"><div class="bar-label"><span>NEXT LEVEL</span><span>${s.xp} / ${s.nextXp} XP</span></div><div class="bar"><span style="width:${Math.min(100, (s.xp / s.nextXp) * 100)}%"></span></div></div><div class="target-panel" id="target-info"></div><div class="subnote">${s.stars} ✦ festival stars this take<br>Seed ${s.seed}</div></div><div class="side-card"><div class="eyebrow">WARDROBE & PROPS</div>${[
      ["weapon", "⚔", "ATTACK"],
      ["wardrobe", "◈", "ARMOR"],
      ["charm", "✦", "MAGIC"],
    ]
      .map(
        ([slot, icon, label]) =>
          `<div class="equipment"><span class="equip-icon">${icon}</span><div><div class="label">${label}</div><div class="item">${esc(s.equip[slot].name)}</div><small>${esc(s.equip[slot].rarity)} · +${s.equip[slot].power}</small>${E.modern(s) ? effectText(s.equip[slot]) : ""}</div></div>`,
      )
      .join(
        "",
      )}</div><div class="side-card log-card"><div class="eyebrow">THE SCRIPT / RECENT EVENTS</div><div class="log" id="log">${s.log
      .slice(-6)
      .reverse()
      .map((l) => `<p class="${esc(l.type)}">${esc(l.text)}</p>`)
      .join("")}</div></div></aside></div></main>${footer()}</div>`;
    common();
    drawPortraits();
    $("#home").onclick = () => {
      save();
      push();
      renderHome();
    };
    $("#sound").onclick = () => {
      profile.settings.sound = !profile.settings.sound;
      save();
      renderGame();
      beep();
    };
    $("#inventory").onclick = () => inventoryMenu();
    $("#spells").onclick = spellbook;
    $("#kit").onclick = concessionMenu;
    $("#game-menu").onclick = gameMenu;
    music.setScene(s.floor);
    $("#skill").onclick = skill;
    $("#heal").onclick = () => action({ type: "potion" });
    $("#wait").onclick = () => action({ type: "wait" });
    $("#descend").onclick = useStairs;
    $$("[data-dir]").forEach((b) => (b.onclick = () => move(b.dataset.dir)));
    $("#dungeon").onclick = mapClick;
    resizeCanvas();
    updateTarget();
    saveLabel();
  }
  function bossCue(s){
    if(!E.current(s))return "";
    const visible=E.visible(s),b=s.enemies.find(e=>e.boss&&visible.has(E.index(s,e.x,e.y)));if(!b)return "";
    if(b.stun>0)return `${b.name} · STUNNED · use your follow-up. Next attack resists stun.`;
    const i=b.intent;if(i?.label==="RECOVERING")return `${b.name} · RECOVERING · safe opening.`;
    if(i?.label.startsWith("TOXIC GROUND"))return `${i.label} turns left · leave green skull tiles.`;
    if(i?.tiles.length)return `${i.label} · ${1+(i.delay||0)} action${i.delay?"s":""} until impact · leave red tiles.${b.stunWard?" COMPOSURE: stun cannot cancel this attack.":""}`;
    return b.stunWard?`${b.name} · COMPOSURE · next attack resists stun; damage still applies.`:"";
  }
  function resizeCanvas() {
    const canvas = $("#dungeon");
    if (!canvas) return;
    const width = Math.floor(canvas.parentElement.clientWidth / 32) * 32;
    canvas.width = Math.max(288, width);
    canvas.height =
      window.innerWidth <= 480 ? 288 : window.innerWidth <= 800 ? 448 : 512;
    draw();
  }
  let view = { x: 0, y: 0 }, combatEffects=[], effectFrame=0, pendingTimer=0;
  const bossFinaleRemaining=()=>Math.max(0,...combatEffects.filter(e=>e.floor===profile.run?.floor&&e.key.startsWith("death-")&&e.key!=="death-mob").map(e=>e.until-performance.now()));
  function queueEffects(events) {
    const now=performance.now(),hero=events.some(e=>[...E.CLASSES.map(c=>c.id),...Object.keys(E.SPELLS)].includes(e.key));
    combatEffects=combatEffects.filter(e=>e.until>now);
    combatEffects.push(...events.map(e=>{
      const death=e.key.startsWith("death-"),boss=death&&e.key!=="death-mob",start=now+(hero&&(death||e.key.startsWith("enemy-"))?180:0);
      return {...e,start,until:start+(boss?2100:death?1100:950)};
    }));
    combatEffects=combatEffects.slice(-24);
    if(combatEffects.length&&!effectFrame)effectFrame=requestAnimationFrame(animateEffects);
  }
  function animateEffects(now) {
    effectFrame=0;combatEffects=combatEffects.filter(e=>e.until>now);
    if(document.hidden){combatEffects=[];return;}
    if(screen==="game")draw();
    if(combatEffects.length)effectFrame=requestAnimationFrame(animateEffects);
  }

  function draw() {
    const canvas = $("#dungeon");
    if (!canvas || screen !== "game") return;
    const ctx = canvas.getContext("2d"),
      s = profile.run,
      t = 32,
      theme = Math.floor((s.floor - 1) / 5),
      vis = E.visible(s),
      cols = Math.ceil(canvas.width / t),
      rows = Math.ceil(canvas.height / t);
    view = {
      x: Math.max(0, Math.min(E.W - cols, s.player.x - Math.floor(cols / 2))),
      y: Math.max(0, Math.min(E.H - rows, s.player.y - Math.floor(rows / 2))),
    };
    ctx.imageSmoothingEnabled = false;
    ctx.fillStyle = "#0c151e";
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    for (let yy = 0; yy < rows; yy++)
      for (let xx = 0; xx < cols; xx++) {
        const x = xx + view.x,
          y = yy + view.y,
          i = E.index(s, x, y);
        if (!s.seen[i]) {
          if ((x * 7 + y * 13) % 37 === 0) {
            ctx.fillStyle = "#1b293033";
            ctx.fillRect(xx * t + 8, yy * t + 9, 2, 2);
          }
          continue;
        }
        A.tile(
          ctx,
          xx * t,
          yy * t,
          t,
          s.grid[i] !== 1,
          theme,
          (x * 79 + y * 37 + s.seed) % 137,
        );
        if (!vis.has(i)) {
          ctx.fillStyle = "#08121dba";
          ctx.fillRect(xx * t, yy * t, t, t);
        }
      }
    for (const o of s.objects) {
      if(o.type==="concession"&&!E.shopFloor(s.floor))continue;
      if (!s.seen[E.index(s, o.x, o.y)]) continue;
      if (!["exit","upstairs"].includes(o.type) && !vis.has(E.index(s, o.x, o.y))) continue;
      A.prop(ctx, o.type==="equipment"?"chest":o.type, (o.x - view.x) * t, (o.y - view.y) * t, t, frame);
      if(o.type==="equipment"){ctx.fillStyle="#abedd0";ctx.font="bold 9px monospace";ctx.fillText("E: GEAR",(o.x-view.x)*t,(o.y-view.y)*t-2);}
      if (["exit","upstairs"].includes(o.type)) {
        ctx.fillStyle = o.type==="upstairs"?"#8dd8e8":"#ffe0a0";
        ctx.font = "bold 9px monospace";
        ctx.textAlign = "center";
        ctx.fillText(o.type==="upstairs"?"UP":"DOWN", (o.x - view.x) * t + 16, (o.y - view.y) * t - 2);
        ctx.textAlign = "left";
      }
    }
    for (const e of s.enemies) {
      for (const p of e.intent?.tiles || []) {
        if (!vis.has(E.index(s,p.x,p.y))) continue;
        const x = (p.x - view.x) * t,
          y = (p.y - view.y) * t;
        const toxic=e.intent.label.startsWith("TOXIC GROUND");
        ctx.fillStyle = toxic?"#a4e56866":"#dc708b44";
        ctx.fillRect(x, y, t, t);
        ctx.strokeStyle = toxic?"#b9ef7d":"#ec8297";
        ctx.lineWidth = 2;
        ctx.strokeRect(x + 2, y + 2, t - 4, t - 4);
        ctx.fillStyle = "#f4b3bc";
        ctx.font = "bold 14px monospace";
        ctx.fillText(toxic?"☠":String(1 + (e.intent?.delay || 0)), x + 12, y + 20);
      }
    }
    for (const e of s.enemies) {
      if (!vis.has(E.index(s, e.x, e.y))) continue;
      const x = (e.x - view.x) * t,
        y = (e.y - view.y) * t;
      if (e.id === target) {
        ctx.strokeStyle = "#e2c581";
        ctx.lineWidth = 1;
        ctx.strokeRect(x + 1.5, y + 1.5, t - 3, t - 3);
      }
      A.sprite(
        ctx,
        e.boss ? ["censor", "horror", "boss"][theme] : e.tempo || e.elite || e.kind,
        e.boss?x-8:x,
        e.boss?y-16:y,
        e.boss?t+16:t,
        frame,
      );
      if(e.tempo){ctx.fillStyle="#91ecdc";ctx.font="bold 9px monospace";ctx.fillText(e.tempo==="runner"?"2× STEP":"2× HIT",x-2,y-7);}
      if(e.boss&&e.stunWard){ctx.strokeStyle="#ffda87";ctx.lineWidth=2;ctx.strokeRect(x-6,y-14,t+12,t+16);ctx.fillStyle="#ffda87";ctx.font="bold 9px monospace";ctx.fillText("COMPOSURE",x-10,y-20);}
      if (e.elite) {
        ctx.strokeStyle="#ecb4f3"; ctx.lineWidth=2;
        ctx.strokeRect(x+2,y+2,t-4,t-4);
        ctx.fillStyle="#ecb4f3";ctx.font="bold 11px monospace";ctx.fillText("★",x+21,y+7);
      }
      if (e.hp < e.maxHp || e.boss) {
        ctx.fillStyle = "#0c1720";
        ctx.fillRect(x + 3, y - 3, 26, 3);
        ctx.fillStyle = e.boss ? "#e0bd78" : "#e18b9d";
        ctx.fillRect(x + 3, y - 3, (26 * e.hp) / e.maxHp, 3);
      }
      if (e.stun) {
        ctx.fillStyle = "#a4dbe8";
        ctx.font = "12px monospace";
        ctx.fillText("z", x + 23, y + 7);
      }
    }
    const px = (s.player.x - view.x) * t,
      py = (s.player.y - view.y) * t;
    ctx.fillStyle = "#e3c48633";
    ctx.fillRect(px + 2, py + 2, t - 4, t - 4);
    A.sprite(ctx, s.classId, px, py, t, frame);
    ctx.strokeStyle = "#d7bb78";
    ctx.lineWidth = 1;
    ctx.strokeRect(px + 1.5, py + 1.5, t - 3, t - 3);
    const now=performance.now(),reduced=matchMedia("(prefers-reduced-motion: reduce)").matches;
    for(const effect of combatEffects)if(effect.floor===s.floor&&now>=effect.start&&effect.until>now){
      // Never disclose offscreen foes or hidden attack tiles.
      if(!vis.has(E.index(s,effect.from.x,effect.from.y)))continue;
      A.effect(ctx,{...effect,tiles:effect.tiles.filter(p=>vis.has(E.index(s,p.x,p.y)))},view,Math.min(1,(now-effect.start)/(effect.until-effect.start)),reduced);
    }
    // Active danger countdowns stay legible above the cosmetic effects.
    if(combatEffects.length)for(const e of s.enemies)for(const p of e.intent?.tiles||[]){
      if(!vis.has(E.index(s,p.x,p.y)))continue;
      const x=(p.x-view.x)*t,y=(p.y-view.y)*t;
      const toxic=e.intent.label.startsWith("TOXIC GROUND");
      ctx.strokeStyle=toxic?"#b9ef7d":"#ec8297";ctx.lineWidth=2;ctx.strokeRect(x+2,y+2,t-4,t-4);
      ctx.fillStyle="#0c151e";ctx.fillRect(x+10,y+8,13,17);
      ctx.fillStyle=toxic?"#b9ef7d":"#f4b3bc";ctx.font="bold 14px monospace";ctx.textAlign="left";ctx.fillText(toxic?"☠":String(1+(e.intent.delay||0)),x+12,y+20);
    }
    const finale=modal?.querySelector(".boss-finale");
    if(finale){
      const death=combatEffects.find(e=>e.key.startsWith("death-")&&e.key!=="death-mob"&&e.floor===s.floor&&e.until>now);
      if(!death){const c=finale.getContext("2d");c.clearRect(0,0,480,120);c.fillStyle="#e0bc78";c.font="bold 14px monospace";c.textAlign="center";c.fillText("BOSS DEFEATED · EXIT UNSEALED",240,66);}
      else {const c=finale.getContext("2d");c.clearRect(0,0,480,120);A.effect(c,death,{x:death.from.x-7,y:death.from.y-1},Math.max(0,(now-death.start)/(death.until-death.start)),reduced);}
    }
    // Tiny, readable explored-map overlay; the camera follows the hero on phones.
    const mx = canvas.width - 116,
      my = 10;
    ctx.fillStyle = "#0b151ddd";
    ctx.fillRect(mx - 5, my - 5, 111, 95);
    for (let y = 0; y < s.h; y++)
      for (let x = 0; x < s.w; x++) {
        const i = E.index(s, x, y);
        if (s.grid[i] && s.seen[i]) {
          ctx.fillStyle = "#638079";
          ctx.fillRect(mx + x * 3, my + y * 3, 2, 2);
        }
      }
    for (const o of s.objects)
      if (["exit","upstairs"].includes(o.type) && s.seen[E.index(s, o.x, o.y)]) {
        ctx.fillStyle = o.type==="upstairs"?"#8dd8e8":"#ffe0a0";
        ctx.fillRect(mx + o.x * 3, my + o.y * 3, 3, 3);
      }
    for(const o of s.objects){
      if(["exit","upstairs"].includes(o.type)||!s.seen[E.index(s,o.x,o.y)]||(o.type==="concession"&&!E.shopFloor(s.floor)))continue;
      ctx.fillStyle=o.type==="concession"?"#bc9ff0":"#9eeac2";
      ctx.fillRect(mx+o.x*3,my+o.y*3,3,3);
    }
    for(const e of s.enemies)if(vis.has(E.index(s,e.x,e.y))){ctx.fillStyle=e.boss?"#ff86b4":"#ef8d88";ctx.fillRect(mx+e.x*3-1,my+e.y*3-1,4,4);}
    ctx.font="8px monospace";ctx.fillStyle="#ef8d88";ctx.fillText("FOES",mx,my+86);ctx.fillStyle="#9eeac2";ctx.fillText("ITEMS",mx+43,my+86);
    ctx.fillStyle = "#efce84";
    ctx.fillRect(mx + s.player.x * 3, my + s.player.y * 3, 3, 3);
  }
  function updateTarget() {
    const el = $("#target-info");
    if (!el) return;
    const s=profile.run, e = s.enemies.find((e) => e.id === target);
    el.innerHTML = e
      ? `<strong>${esc(e.name)}</strong> · ${e.hp}/${e.maxHp} HP<br><small>ATK ${e.atk}${e.armor ? ` · ARM ${e.armor}` : ""} · </small><small>${e.stun ? `Stunned for ${e.stun} turn${e.stun===1?"":"s"}` : e.intent?.label==="RECOVERING" ? "Recovering · strike now" : e.intent?.label.startsWith("TOXIC GROUND") ? `${esc(e.intent.label)} turns left · leave green tiles` : e.intent ? `${esc(e.intent.label)} · ${1 + (e.intent.delay || 0)} turn${e.intent.delay ? "s" : ""} · leave red tiles` : e.alert ? "Closing in on you" : "Hasn’t spotted you"}</small>${e.tempo?`<p class="elite-tip">${e.tempo==="runner"?"FAST · Two actions: move twice, or move once and strike immediately. Guard, stun, or keep your distance. Standing attacks still wind up.":"DOUBLE STRIKE · Two weaker hits on the marked tile. Sidestep the windup or guard both hits."}</p>`:""}${e.boss&&E.current(s)?`<p class="elite-tip">${s.floor===5?"CENSOR · Dodge the cross diagonally, step sideways out of the beam, or stand inside the redaction ring.":s.floor===10?"HORROR · Escape the smash. Green toxic ground hurts for two more turns; the Horror holds still while it lingers. Back away from its howl.":"EXECUTIVE · Dodge the takeover, step outside the wide contract lane, and use Casting Call to thin the understudies."} Attacks wind up for two turns, then leave a recovery opening.</p>`:""}${e.boss&&e.stunWard?`<p class="elite-tip">COMPOSURE · Stun cannot interrupt the next attack. Damage still applies; dodge its marked tiles.</p>`:""}${s.classId==="scream"&&e.boss?'<p class="elite-tip">BOSS COMBO · Get adjacent, then Final Girl → melee. Bosses allow one stunned follow-up, then resist stun until their next attack fires.</p>':""}${e.elite?`<p class="elite-tip">${e.elite==="projector"?"RARE · Break sight or sidestep the beam. Close in during its two-turn recovery.":"RARE · Step off its rush line, then strike during its two-turn recovery."}${e.cooldown?` Recovery: ${e.cooldown} turns.`:""}</p>`:""}`
      : "No enemies in sight.";
  }
  function mapClick(ev) {
    cancelWalk();
    const s = profile.run;
    if (!s || modal) return;
    const canvas = $("#dungeon"),
      r = canvas.getBoundingClientRect(),
      x =
        Math.floor(((ev.clientX - r.left) * canvas.width) / r.width / 32) +
        view.x,
      y =
        Math.floor(((ev.clientY - r.top) * canvas.height) / r.height / 32) +
        view.y;
    const e = s.enemies.find(
      (e) => e.x === x && e.y === y && E.visible(s).has(E.index(s, x, y)),
    );
    if (e) {
      target = e.id;
      updateTarget();
      draw();
      if (armed) {
        const type = armed;
        armed = null;
        action(
          type === "skill"
            ? { type: "skill", target }
            : { type: "spell", spell: type, target },
        );
      } else if (E.dist(e, s.player) === 1)
        action({ type: "move", dx: x - s.player.x, dy: y - s.player.y });
      else {
        notice =
          "Target selected. Use your class ability or a spell, or move closer.";
        $("#notice").textContent = notice;
      }
      return;
    }
    if (armed) {
      armed = null;
      notice = "Targeting cancelled.";
      renderGame();
      return;
    }
    if (
      x === s.player.x &&
      y === s.player.y &&
      s.objects.some((o) => ["exit","upstairs","equipment"].includes(o.type) && o.x === x && o.y === y)
    ) {
      useStairs();
      return;
    }
    if (Math.abs(x - s.player.x) + Math.abs(y - s.player.y) === 1)
      action({ type: "move", dx: x - s.player.x, dy: y - s.player.y });
    else {
      walkTo({ x, y });
    }
  }
  function walkTo(destination) {
    const token = ++walkToken;
    function step() {
      if (
        token !== walkToken ||
        modal ||
        screen !== "game" ||
        !profile.run ||
        document.hidden
      )
        return;
      const s = profile.run,
        vis = E.visible(s);
      if (
        s.ended ||
        s.pending ||
        (s.player.x === destination.x && s.player.y === destination.y)
      )
        return;

      const next = E.path(s, s.player, destination, false, true);
      if (!next) {
        notice = "Choose a reachable, explored floor tile.";
        $("#notice").textContent = notice;
        return;
      }
      action(
        { type: "move", dx: next.x - s.player.x, dy: next.y - s.player.y },
        true,
      );
      if (token === walkToken) setTimeout(step, 110);
    }
    step();
  }
  function move(d) {
    const dirs = { up: [0, -1], down: [0, 1], left: [-1, 0], right: [1, 0] };
    const [dx, dy] = dirs[d];
    armed = null;
    return action({ type: "move", dx, dy });
  }
  function action(a, automatic = false) {
    if (!automatic) cancelWalk();
    if (modal || !profile.run || bossFinaleRemaining()>0) return;
    const s = profile.run,
      oldFloor = s.floor,
      oldHp = s.hp,
      beforeSight = new Set(s.enemies.filter(e=>E.visible(s).has(E.index(s,e.x,e.y))).map(e=>e.id)),
      oldPosition = `${s.player.x},${s.player.y}`,
      result = E.act(s, a);
    notice = result.ok ? (result.effects||[]).filter(e=>!e.key.startsWith("enemy-")).map(e=>e.label).filter(Boolean).join(" · ") : result.reason;
    if (result.ok) {
      const visibleNow=E.visible(s),spotted=s.enemies.some(e=>visibleNow.has(E.index(s,e.x,e.y))&&(s.floor!==oldFloor||!beforeSight.has(e.id)));
      if(spotted){cancelWalk();heldInput.stop();notice="Enemy spotted · travel interrupted.";}
      queueEffects(result.effects||[]);
      progressRecord(s);
      archiveRun();
      if(!s.practice)profile.meta.bestFloor = Math.max(profile.meta.bestFloor, s.deepest||s.floor);
      save();
      beep(s.hp < oldHp ? "hurt" : s.floor !== oldFloor ? "scene" : "step");
    }
    const hadFocus = document.activeElement?.id === "dungeon";
    renderGame();
    if (hadFocus) $("#dungeon").focus({ preventScroll: true });
    showPending();
    if(result.ok && !modal && !s.ended && E.atShop(s) && a.type==="move" && oldPosition!==`${s.player.x},${s.player.y}` && s.objects.some(o=>o.type==="concession"&&E.dist(o,s.player)===0))concessionMenu();
    return result;
  }
  function concessionMenu() {
    const s=profile.run, shop=s.objects.find(o=>o.type==="concession"&&E.dist(o,s.player)===0);
    if(!shop||!E.atShop(s))return;
    const safe=!s.enemies.some(e=>e.alert&&E.dist(e,s.player)<8);
    openModal("The midnight concession stand.",`<div class="eyebrow">CONCESSIONS / ${s.gold} GOLD</div><p class="${safe?'':'shop-warning'}" role="status">Supplies can be bought repeatedly; equipment is one per stand. Purchases spend a turn. ${safe?"A little preparation before the next scene.":"Buying and selling are blocked: an alerted monster is within 7 tiles. Move away or defeat it, then return."}</p><div class="shop-grid">${E.shopOffers(s,shop).map(o=>`<button id="buy-${o.id}" ${o.sold||!safe||s.gold<o.price?"disabled":""}><strong>${esc(o.name)}</strong><span>${o.sold?"SOLD OUT":o.price+" GOLD"}</span><small>${esc(o.text)}</small>${o.item?`<small>+${o.item.power} ${esc(o.item.slot)}</small>${effectText(o.item)}`:""}</button>`).join("")}</div>`,[{label:"Sell equipment",action:sellMenu},{label:"Back to the set",action:closeModal}]);
    for(const o of E.shopOffers(s,shop))$("#buy-"+o.id).onclick=()=>{closeModal();const r=action({type:"buy",choice:o.id});if(!r?.ok)toast(r?.reason||"Purchase unavailable.");if(!modal)concessionMenu();};
  }
  function recordsMenu(mode="standard", community=null) {
    const rows=(profile.meta.records||[]).filter(r=>r.difficulty===mode).sort((a,b)=>b.score-a.score||a.turns-b.turns);
    const names=Object.fromEntries(E.CLASSES.map(c=>[c.id,c.name]));
    const stats=E.CLASSES.map(c=>{const r=profile.meta.classStats?.[c.id+":"+mode];return `<tr><th>${esc(c.name)}</th><td>${r?.bestCleared||0}/15</td><td>${r?.bestFloor||0}</td><td>${r?.wins||0}/${r?.runs||0}</td><td>${(r?.bestScore||0).toLocaleString()}</td><td>${r?.fastestWin||"—"}</td></tr>`;}).join("");
    const table=(entries,empty="Finish a take by death or victory to set a score.")=>`<div class="table-scroll"><table><thead><tr><th>Class / player</th><th>Result</th><th>Score</th><th>Cleared</th><th>Kills</th><th>Turns</th></tr></thead><tbody>${entries.length?entries.map(r=>`<tr><td>${esc(r.player||names[r.classId])}${r.player?`<small>${esc(names[r.classId])}</small>`:""}</td><td>${r.practice?"Test · ":""}${r.won?"Victory":"Death"}</td><td>${r.score.toLocaleString()}</td><td>${r.cleared}/15</td><td>${r.kills}</td><td>${r.turns}</td></tr>`).join(""):`<tr><td colspan=6>${esc(empty)}</td></tr>`}</tbody></table></div>`;
    openModal("The Roxy record book.",`<label for="record-mode">Screening</label><select id="record-mode"><option value="matinee" ${mode==="matinee"?"selected":""}>Matinee · easy · 1× score</option><option value="standard" ${mode==="standard"?"selected":""}>Midnight · medium · 2× score</option><option value="premiere" ${mode==="premiere"?"selected":""}>Premiere · hard · 3.5× score</option></select><h3>Your cast</h3><div class="table-scroll"><table><thead><tr><th>Class</th><th>Cleared</th><th>Reached</th><th>Wins / finished</th><th>Best score</th><th>Fastest win (turns)</th></tr></thead><tbody>${stats}</tbody></table></div><h3>Your high scores</h3>${table(rows)}<h3>Recent finished takes</h3>${table((profile.meta.recentRuns||[]).filter(r=>r.difficulty===mode),"Deaths and victories will appear here, including scores below your personal best.")}<p class="subnote">Base points: 100 per kill, 750 per boss, 400 per scene cleared, up to 1,440 for scene pace, and 5,000 for saving the reel. Each scene's pace bonus falls by 8 per turn through turn 180, including revisits and stair travel. Each floor is scored once. Summons and normal kills beyond the floor grind limit give no kill points. Test takes stay out of high scores. Every death and victory is saved automatically; the last 20 results are kept alongside your high scores. Earlier takes have no pace bonus because they did not store scene timings. Final score multiplier: Matinee (easy) 1×, Midnight (medium) 2×, Premiere (hard) 3.5×. Existing records are adjusted once. Difficulty boards are separate; time is measured in turns, never seconds.</p><h3>Community scoreboard</h3>${community?table(community,"No shared scores in this screening yet."):'<p>Casual scores shared by Roxy players. Posting is optional; account saves stay private.</p><button id="load-board">View community scores</button>'}${config.userId&&profile.run?.ended&&!profile.run?.practice?'<button id="post-score">Post last score with my Roxy display name</button>':!config.userId?'<p class="subnote">Log in through Save to post a finished take. Guest scores stay on this device.</p>':""}`, [{label:"Close",action:closeModal}]);
    modal.classList.add("records-dialog");
    $("#record-mode").focus();
    $("#record-mode").onchange=e=>recordsMenu(e.target.value);
    if($("#load-board"))$("#load-board").onclick=async()=>{try{const r=await fetch((config.boardUrl||"/qa/scores")+"?difficulty="+mode,{cache:"no-store"});if(!r.ok)throw Error();const data=await r.json();recordsMenu(mode,data.scores||[]);}catch{toast("Community board is unavailable. Your records are kept.");}};
    if($("#post-score"))$("#post-score").onclick=async()=>{try{await push();if(dirty||conflict)throw Error("Save this take to your account first.");const r=await fetch(config.boardUrl||"/qa/scores",{method:"POST",headers:{"Content-Type":"application/json","X-WP-Nonce":config.nonce},credentials:"same-origin",body:JSON.stringify({runId:profile.run.runId})});const data=await r.json();if(!r.ok)throw Error(data.message||"Unable to post score.");toast("Score posted to the Roxy board.");recordsMenu(profile.run.difficulty,data.scores||[]);}catch(e){toast(e.message||"Score could not be posted.");}};
  }
  function useStairs() {
    const s=profile.run;
    if(s.objects.some(o=>o.type==="equipment"&&E.dist(o,s.player)===0))return action({type:"pickup"});
    const up=s.objects.some(o=>o.type==="upstairs"&&E.dist(o,s.player)===0);
    return action({type:up?"ascend":"descend"});
  }
  function atConcession(s) {
    return !s.ended && E.atShop(s);
  }
  function quickChoice(s) {
    const key=s.quickSpell && s.spells.includes(s.quickSpell)?s.quickSpell:"skill";
    return {key,name:key==="skill"?E.classInfo(s).skill:E.SPELLS[key].name,
      cost:E.castCost(s,key==="skill"?"skill":"spell",key)};
  }
  function skill() {
    const s=profile.run, q=quickChoice(s);
    armed=null;
    action(q.key==="skill"?{type:"skill",target}:{type:"spell",spell:q.key,target});
  }
  async function testingRequest(command,extra={}){
    if(!config.canTest||!config.testingUrl)throw Error("Testing tools are private.");
    const r=await fetch(config.testingUrl,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-WP-Nonce":config.nonce},body:JSON.stringify({command,...extra})}),data=await r.json();
    if(!r.ok)throw Error(data.message||"Testing request failed.");return data;
  }
  function testingMenu(){
    if(!config.canTest)return;
    const s=profile.run;
    openModal("Jason’s test booth.",`<div class="eyebrow">PRIVATE TESTING / ${testingEnabled?"ENABLED":"OFF"}</div><p>Warp makes a separate test take and backs up your normal take on your account. Test takes never improve high scores or class records. Restore your normal take when finished.</p>${testingEnabled&&s?`<label for="warp-floor">Destination scene</label><select id="warp-floor">${Array.from({length:15},(_,i)=>`<option value="${i+1}" ${i+1===s.floor?"selected":""}>Scene ${i+1}${(i+1)%5===0?" · boss":""}</option>`).join("")}</select><label for="warp-build">Test build</label><select id="warp-build"><option value="current">Keep my build · restore health/focus</option><option value="prepared">Floor-ready class build · test gear and spells</option></select><label for="warp-code">Or type a cheat code</label><input id="warp-code" placeholder="warp 10" autocomplete="off"><p class="subnote">Enter a code such as warp 10, or choose a scene with arrows and press Enter. Shift+T opens this booth while testing is enabled.</p>`:!s?"<p>Choose a class and start a take before warping.</p>":""}`,[
      ...(testingEnabled&&s?[{label:"Warp to scene",primary:true,action:()=>warpTo(Number($("#warp-floor").value),$("#warp-build").value==="prepared")}]:[]),
      {label:testingEnabled?"Turn testing off":"Enable testing tools",action:async()=>{if(testingBusy)return;testingBusy=true;try{const d=await testingRequest(testingEnabled?"disable":"enable");testingEnabled=d.enabled;closeModal();screen==="game"?renderGame():renderHome();testingMenu();}catch(e){toast(e.message);}finally{testingBusy=false;}}},
      ...(s?.practice?[{label:"Restore normal take & turn testing off",action:restoreNormalTake}]:[]),
      {label:"Back",action:closeModal}
    ]);
    modal.classList.add("testing-dialog");
    if($("#warp-code"))$("#warp-code").onkeydown=e=>{if(e.key!=="Enter")return;e.preventDefault();e.stopPropagation();const m=/^warp\s+([1-9]|1[0-5])$/i.exec(e.target.value.trim());if(!m){toast("Use warp 1 through warp 15.");return;}warpTo(Number(m[1]),$("#warp-build").value==="prepared");};
    if($("#warp-floor"))$("#warp-floor").focus();
  }
  async function warpTo(floor,prepared){
    if(testingBusy||!testingEnabled||!profile.run)return;
    const original=profile.run;testingBusy=true;
    try{
      const permit=await testingRequest("warp",{floor,payload:profile});
      if(profile.run!==original)throw Error("The take changed. Open testing and try again.");
      const result=E.warpForTesting(original,floor,permit,prepared);if(!result.ok||!E.valid(result.run))throw Error(result.reason||"Warp could not be prepared.");
      combatEffects=[];profile.run=result.run;target=null;armed=null;closeModal();notice=`TEST TAKE · Scene ${floor}. Your normal take is backed up.`;save();renderGame();$("#dungeon").focus({preventScroll:true});
    }catch(e){toast(e.message);}finally{testingBusy=false;}
  }
  async function restoreNormalTake(){
    if(testingBusy)return;testingBusy=true;
    try{const data=await testingRequest("restore");if(!validProfile(data.payload))throw Error("Normal backup is incompatible.");profile=audioDefaults(data.payload);music.setEnabled(!!profile.settings.music);testingEnabled=false;combatEffects=[];target=null;armed=null;closeModal();save();renderGame();showPending();toast("Normal take restored. Testing is off.");}catch(e){toast(e.message);}finally{testingBusy=false;}
  }
  function gameMenu() {
    const s=profile.run;
    openModal("Between takes.",'<p>The world waits. Use arrows to choose, Enter to open, and Escape to return to the set.</p>',[
      {label:"Resume the take",primary:true,action:closeModal},
      {label:"Spellbook · choose Q",action:spellbook},
      {label:"Inventory · I",action:()=>inventoryMenu()},
      {label:"Concessions",disabled:!atConcession(s),action:concessionMenu},
      {label:"Records",action:()=>recordsMenu(s.difficulty)},
      ...(config.canTest?[{label:`Testing tools · ${testingEnabled?"Shift+T":"off"}`,action:testingMenu}]:[]),
      {label:"Save & backups",action:saveMenu},
      {label:"How to play",action:help},
      {label:`Music ${profile.settings.music?"on":"off"}`,action:async()=>{await $("#music").onclick();gameMenu();}},
      {label:`Sound ${profile.settings.sound?"on":"off"}`,action:()=>{profile.settings.sound=!profile.settings.sound;save();renderGame();gameMenu();}},
      {label:"Back to casting",action:()=>{closeModal();save();renderHome();}}
    ]);
    modal.classList.add("game-menu");
  }
  function showPending() {
    const s = profile.run;
    if (!s) return;
    clearTimeout(pendingTimer);
    const remaining=bossFinaleRemaining();
    if(remaining>0){
      cancelWalk();heldInput.stop();qInput.cancel();
      pendingTimer=setTimeout(()=>{if(profile.run===s&&screen==="game"&&!modal)showPending();},Math.ceil(remaining)+20);
      return;
    }
    if (s.ended) {
      endScreen();
      return;
    }
    if (s.pending?.type === "talent") {
      openModal(
        `Level ${s.level}. Rewrite your role.`,
        `<div class="eyebrow">CHARACTER PROGRESSION</div><p>Each level adds health and focus. Choose one lasting talent; new takes gain a base attack point every third level.</p>`,
        [
          [
            "power",
            "Power",
            E.modern(s)
              ? "+1 attack. Improve every melee hit."
              : "+2 attack. Make every prop hit harder.",
          ],
          [
            "vitality",
            "Vitality",
            E.modern(s)
              ? "+6 max health. Restore 6 health. Armor comes from gear."
              : "+10 max health, heal 10, and +1 armor.",
          ],
          [
            "arcana",
            "Arcana",
            E.modern(s)
              ? "+2 spell power and +2 max focus. Recover 2 focus."
              : "+3 spell power and +4 maximum focus.",
          ],
        ].map(([key, title, desc]) => ({
          label: title,
          description: desc,
          action: () => {
            closeModal();
            action({ type: "choose", choice: key });
          },
        })),
        true,
      );
    }
    if (s.pending?.type === "loot") {
      const item=s.pending.item,old=s.equip[item.slot],room=(s.inventory||[]).length<E.INVENTORY_LIMIT;
      openModal("Something for your next scene.",
        `<div class="eyebrow">FOUND EQUIPMENT / ${esc(item.slot)}</div>${gearCompare(item,old)}${room?"":'<p class="subnote">Inventory full. Equip leaves your previous gear on this tile. Pick Up needs a free slot. You can also leave this find here.</p>'}`,[
          {label:"Equip",primary:true,action:()=>{closeModal();action({type:"choose",choice:"equip"});}},
          {label:"Pick Up",disabled:!room,action:()=>{closeModal();action({type:"choose",choice:"store"});}},
          {label:"Inventory",action:()=>{closeModal();inventoryMenu(true);}},
          {label:"Leave it",action:leaveFind}
        ],true);
      modal.addEventListener("cancel",ev=>{ev.preventDefault();leaveFind();});
    }
  }
  function leaveFind(){closeModal();action({type:"choose",choice:"leave"});}
  function gearCompare(item,old) {
    const label={weapon:"attack",wardrobe:"armor",charm:"spell power"}[item.slot];
    return `<div class="compare"><div><small>CURRENTLY EQUIPPED</small><strong>${esc(old.name)}</strong><span>+${old.power} ${label}</span>${effectText(old)}</div><div class="new-item"><small class="rare">${esc(item.rarity.toUpperCase())}</small><strong>${esc(item.name)}</strong><span>+${item.power} ${label}</span>${effectText(item)}<p class="subnote">${item.power>old.power?`+${item.power-old.power} base bonus. Compare effects too.`:item.power===old.power?"Same base strength. Compare the effects.":`${old.power-item.power} lower than your current prop`}</p></div></div>`;
  }
  function inventoryDialog(title,body,buttons,fromLoot) {
    openModal(title,body,buttons,fromLoot);
    modal.classList.add("inventory-dialog");
    if(fromLoot)modal.addEventListener("cancel",()=>{closeModal();showPending();});
  }
  function inventoryMenu(fromLoot=false) {
    const s=profile.run;if(!s)return;
    fromLoot=fromLoot||s.pending?.type==="loot";
    const bag=s.inventory||[];
    inventoryDialog("Wardrobe & prop case.",
      `<div class="eyebrow">INVENTORY / ${bag.length} OF ${E.INVENTORY_LIMIT} SPARES</div><p>Equip between fights: each swap spends one turn. Sell spares at concessions on floors 4, 9, and 14.${fromLoot?" Your new find is waiting. Leave a spare on this floor to make room.":""}</p><h3>Equipped</h3><div class="inventory-equipped">${["weapon","wardrobe","charm"].map(slot=>`<div><small>${esc(slot.toUpperCase())}</small><strong>${esc(s.equip[slot].name)}</strong><span>+${s.equip[slot].power}</span>${effectText(s.equip[slot])}</div>`).join("")}</div><h3>Spare equipment</h3><div class="inventory-list">${bag.length?bag.map((item,i)=>`<button data-bag="${i}"><small>${esc(item.slot.toUpperCase())} / ${esc(item.rarity)}</small><b>${esc(item.name)} · +${item.power}</b>${effectText(item)}</button>`).join(""):'<p class="subnote">Your case is empty. Choose Pick Up on a new find, or equip it to keep your old gear here.</p>'}</div>`,
      [...(fromLoot?[{label:"Leave this find here",action:()=>{closeModal();action({type:"choose",choice:"leave"});}}]:[]),{label:fromLoot?"Back to the find":"Back to the set",action:()=>{closeModal();if(fromLoot)showPending();}}],fromLoot);
    $$("[data-bag]").forEach(b=>b.onclick=()=>inventoryDetail(Number(b.dataset.bag),fromLoot));
    if(bag.length)modal.querySelector('[data-bag="0"]').focus();
    else if(fromLoot)modal.querySelector('[data-option="1"]').focus();
  }
  function inventoryDetail(index,fromLoot=false) {
    const s=profile.run,item=s.inventory?.[index];if(!item)return inventoryMenu(fromLoot);
    const safe=E.inventorySafe(s);
    inventoryDialog(item.name,
      `<div class="eyebrow">SPARE / ${esc(item.slot)}</div>${gearCompare(item,s.equip[item.slot])}<p class="subnote">${fromLoot?"Finish choosing your new find before equipping spares.":safe?"Equipping keeps your current piece in this slot and spends one turn.":"Retreat from alerted foes before changing equipment."} Sell equipment at concessions. Items left on the floor can be retrieved with E.</p>`,[
        {label:"Equip · 1 turn",primary:true,disabled:fromLoot||s.ended||!safe,action:()=>inventoryAction({type:"equipItem",index},fromLoot)},
        {label:"Leave on floor",disabled:s.ended||(!fromLoot&&!safe),action:()=>{
          inventoryDialog("Leave this spare here?",`<p>${esc(item.name)} will stay on this floor. Stand here and press E to retrieve it.</p>`,[
            {label:"Keep the item",action:()=>inventoryDetail(index,fromLoot)},
            {label:"Leave on floor",action:()=>inventoryAction({type:"dropItem",index},fromLoot)}
          ],fromLoot);
        }},
        {label:"Back to inventory",action:()=>inventoryMenu(fromLoot)}
      ],fromLoot);
  }
  function sellMenu() {
    const s=profile.run;if(!atConcession(s))return;
    const safe=E.inventorySafe(s),bag=s.inventory||[];
    openModal("Sell spare equipment.",`<div class="eyebrow">CONCESSIONS / ${s.gold} GOLD</div><p class="${safe?'':'shop-warning'}" role="status">${safe?"Your equipped gear stays with you.":"Selling is blocked: an alerted monster is within 7 tiles. Move away or defeat it, then return. Your equipped gear stays with you."}</p><div class="inventory-list">${bag.length?bag.map((item,i)=>`<button data-sell="${i}" ${safe?"":"disabled"}><b>${esc(item.name)}</b><span>${E.sellValue(item)} GOLD</span>${effectText(item)}</button>`).join(""):'<p>No spare equipment to sell.</p>'}</div>`,[{label:"Back to concessions",action:concessionMenu}]);
    modal.classList.add("inventory-dialog");
    $$("[data-sell]").forEach(b=>b.onclick=()=>{
      const index=Number(b.dataset.sell);closeModal();const result=action({type:"sellItem",index});
      if(!result?.ok)toast(result?.reason||"Cannot sell here.");if(!modal)sellMenu();
    });
  }

  function inventoryAction(a,fromLoot) {
    closeModal();const r=action(a);
    if(!r?.ok)toast(r?.reason||"That inventory action is unavailable.");
    if(profile.run?.ended)return;
    if(fromLoot&&profile.run.pending?.type==="loot"){closeModal();inventoryMenu(true);}
    else if(!modal)inventoryMenu();
  }
  function endScreen() {
    const s = profile.run;
    openModal(
      s.won ? "That’s a wrap." : "Every star gets another take.",
      `<div class="eyebrow">${s.won ? "THE FINAL REEL IS HOME" : "CUT / RUN COMPLETE"}</div><p>${s.won ? "You crossed fifteen haunted scenes and broke the studio curse. The Roxy lights up again." : esc(s.log[s.log.length - 1]?.text || "Your take has ended.")}</p><p class="run-score">${E.score(s).toLocaleString()+" POINTS · "+E.scoreMultiplier(s.difficulty)+"× · "+(s.won?"VICTORY":"DEATH")} · ${s.kills} kills · ${s.turn} turns</p>${E.current(s)?`<details><summary>Scene pace and kills</summary><div class="table-scroll"><table><tr><th>Scene</th><th>Turns</th><th>Kills</th><th>Base pace bonus</th></tr>${s.sceneResults.map(r=>`<tr><td>${r.floor}</td><td>${r.turns}</td><td>${r.kills}</td><td>${Math.max(0,180-r.turns)*8}</td></tr>`).join("")}</table></div></details>`:""}<div class="history-stats"><div><strong>${s.floor}/15</strong><small>SCENES</small></div><div><strong>${s.level}</strong><small>LEVEL</small></div><div><strong>${s.stars} ✦</strong><small>STARS KEPT</small></div></div><p class="subnote">${E.modern(s) ? "Tip: leave red tiles before the countdown ends. Guard reduces a hit when you cannot escape. Match prop effects to your class passive." : "Tip: leave red tiles before the next turn. Wait safely to recover focus. This classic take uses the original rules."}</p>`,
      [
        { label: "Inspect last scene", action: closeModal },
        { label: "View records", action: () => recordsMenu(s.difficulty) },
        {
          label: "Back to casting",
          primary: true,
          action: () => {
            closeModal();
            renderHome();
          },
        },
      ],
    );
  }
  function openModal(title, body, buttons = [], required = false) {
    heldInput.stop();
    qInput.cancel();
    cancelWalk();
    if (modal) closeModal();
    lastFocus = document.activeElement;
    modal = document.createElement("dialog");
    modal.classList.toggle("keyboard-choice", required);
    modal.innerHTML = `<h2 id="dialog-title">${esc(title)}</h2>${combatEffects.some(e=>e.floor===profile.run?.floor&&e.key.startsWith("death-")&&e.key!=="death-mob"&&e.until>performance.now())?'<canvas class="boss-finale" width="480" height="120" aria-label="Boss defeated animation"></canvas>':""}${body}<p class="subnote" id="choice-help">Use ↑ ↓ or ← → to choose. Press Enter to confirm.</p><div class="${buttons.some((b) => b.description) ? "options" : "modal-footer"}">${buttons.map((b, i) => `<button data-option="${i}" ${b.disabled?"disabled":""} class="${b.primary ? "primary" : ""}">${b.description ? `<b>${esc(b.label)}</b><small>${esc(b.description)}</small>` : esc(b.label)}</button>`).join("")}</div>`;
    modal.setAttribute("aria-labelledby", "dialog-title");
    modal.setAttribute("aria-describedby", "choice-help");
    modal.querySelectorAll(".table-scroll").forEach(el=>{el.tabIndex=0;el.setAttribute("aria-label","Scrollable records table. Arrow keys scroll; Enter moves to the next control.");});
    modal.addEventListener("keydown",ev=>menuKey(ev,ev.currentTarget));
    modal.addEventListener("cancel", (e) => {
      if (required) e.preventDefault();
      else {
        e.preventDefault();
        closeModal();
      }
    });
    document.body.appendChild(modal);
    buttons.forEach(
      (b, i) =>
        (modal.querySelector(`[data-option="${i}"]`).onclick = b.action),
    );
    modal.showModal();
    menuItems(modal)[0]?.focus();
  }
  function closeModal() {
    if (modal) {
      modal.close();
      modal.remove();
      modal = null;
      if(screen==="game") $("#dungeon")?.focus({preventScroll:true});
      else if (lastFocus?.isConnected) lastFocus.focus({ preventScroll: true });
    }
  }
  function help() {
    openModal(
      "The world waits for you.",
      `<div class="eyebrow">YOUR FIRST MIDNIGHT SCREENING</div><div class="help-grid"><p><b>Take one step at a time</b><kbd>WASD / arrows</kbd> move. Bump an enemy to attack. Hold an arrow or WASD key to keep moving or attacking, even with enemies nearby. Every repeated action gives enemies a turn; release the key to stop. Newly spotted enemies interrupt travel; press again to continue. Use the pad or tap an explored floor tile to walk there. Automatic walking stops at the destination, blocked paths, your next manual action, or an open choice. Time moves only when you act.</p><p><b>Read the red tiles</b>Stepping beside an ordinary melee enemy lets it strike immediately. Guard to let it approach instead; approaching uses its turn. Reel Runners can move one tile and strike immediately, or move two tiles without attacking. Other attacks mark where they will strike. Leave the marked tiles before the strike. On new takes, most attacks allow one move; large boss attacks allow two, shown by a 2→1 countdown. Classic takes allow one move. Casting, healing, attacking, and waiting also spend a turn.</p><p><b>Use your leading role</b>Tap <kbd>Q</kbd> to cast your selected ability. Hold <kbd>Q</kbd> to open the spellbook, then use arrows and Enter to assign a class ability or learned spell to Q. Selection is free; casting costs a turn and focus. <kbd>Tab</kbd> cycles visible targets. <kbd>Esc</kbd> or <kbd>M</kbd> opens all game menus.</p><p><b>Find the next scene</b>Explore for gold exit stairs, marked EXIT and shown in gold on the minimap. Stand on them and press <kbd>E</kbd>, or tap your hero. Boss floors 5, 10, and 15 require a boss kill. New takes have blue return stairs at each entrance after floor 1. Press E there to go back. Floors pause while away; enemies, loot, and concession stock persist. Stairs spend a turn in the room you leave. Only entering a new deepest floor grants scene recovery; returning never refills supplies.</p><p><b>Build between scenes</b>Trunks offer gear to pick up or equip. Equipping keeps your old piece. Press <kbd>I</kbd> for your 12-slot prop case; compare spares with arrows and Enter. Swap builds safely between fights; a swap spends one turn. Level-ups offer talents. Use arrow keys and Enter for both choices. Spellbooks teach magic. Green rooms restore 10 health and 4 focus on new takes (12 health in Matinee). <kbd>H</kbd> uses a tonic; <kbd>Space</kbd> guards: 45% less incoming damage for one turn. New takes recover focus from kills, green rooms, and scene changes; waiting does not refill it.</p><p><b>Make your own pace</b>Reinforcements arrive after 10–30 active turns per floor, outside your sight, and cannot attack on arrival. Newly spotted enemies interrupt queued travel with a small status alert. Health recovers by 1 every 8 turns and focus by 1 every 6 turns, including turns spent guarding; menus and real-world waiting do not advance recovery. Each floor keeps its timer when you leave. Normal enemy XP, gold, loot and kill points stop at the displayed level cap; one-time boss rewards remain. No hunger, durability, or real-time clock. Matinee is a gentler mode. Runs end on death; festival stars and your history remain. No stars are needed to unlock a class.</p></div><p class="subnote">Buy supplies only while standing at a concession counter. The Concessions button stays gray elsewhere. Bosses allow one stunned follow-up, then resist another interruption until an attack fires. Inspect prop effects and class passives to build combinations. Classic saves keep their original rules. Original art, sounds, and code. Prototype v0.15. Rare foes have purple frames: read their tells, dodge, then punish recovery. Concessions on floors 4, 9, and 14 buy your spare equipment and sell supplies. Leave spare gear on a floor and retrieve it with E. Music can be toggled independently of sound effects. Records tracks each class and separate difficulty boards.</p>`,
      [{ label: "Got it · roll camera", primary: true, action: closeModal }],
    );
  }
  function spellbook() {
    const s=profile.run;
    if(!s)return;
    const q=quickChoice(s), c=E.classInfo(s);
    openModal("Choose your Q ability.",
      `<div class="eyebrow">SPELLBOOK / ${s.mp} FOCUS</div><p>Tap Q to cast. Hold Q to change. Choosing an ability costs no turn or focus. Targeted magic needs a clear line of sight; Tab cycles visible targets.</p><div id="spell-list">${["skill",...s.spells].map(k=>`<button class="spell-button" data-spell="${k}" aria-pressed="${q.key===k}" ${s.ended?"disabled":""}><b>${q.key===k?"Q · ":""}${esc(k==="skill"?c.skill:E.SPELLS[k].name)} · ${E.castCost(s,k==="skill"?"skill":"spell",k)} focus</b><small>${esc(k==="skill"?c.description+" "+E.passiveInfo(s).text:E.spellText(s,k))}</small></button>`).join("")}</div>`,
      [{label:"Back to the set",action:closeModal}]);
    $$("[data-spell]").forEach(b=>b.onclick=()=>{
      const key=b.dataset.spell;closeModal();
      const r=action({type:"equipSpell",spell:key});
      if(r?.ok){notice=`Q ready: ${quickChoice(s).name}. Tap Q to cast; hold Q to change.`;$("#notice").textContent=notice;}
      $("#dungeon")?.focus({preventScroll:true});
    });
    modal.querySelector(`[data-spell="${q.key}"]:not(:disabled)`)?.focus();
  }
  function menuItems(scope) {
    return [...scope.querySelectorAll('button:not(:disabled),a[href],select,summary,[tabindex="0"]')].filter(el=>el.getClientRects().length && !el.closest('[hidden]'));
  }
  function menuKey(ev,scope) {
    const el=document.activeElement, direction={ArrowUp:-1,ArrowLeft:-1,ArrowDown:1,ArrowRight:1}[ev.key];
    if(["INPUT","TEXTAREA"].includes(el?.tagName))return;
    const items=menuItems(scope), index=items.indexOf(el);
    if(direction && (el?.tagName==="SELECT" || el?.classList.contains("table-scroll")))return;
    if(direction || ev.key==="Enter") {
      ev.preventDefault();ev.stopPropagation();
      if(ev.repeat)return;
      if(direction || el?.tagName==="SELECT" || el?.classList.contains("table-scroll")) {
        items[(index+(direction||1)+items.length)%items.length]?.focus();
      } else el?.click();
    }
  }
  function exportBackup() {
    const blob = new Blob([JSON.stringify(profile, null, 2)], {
        type: "application/json",
      }),
      url = URL.createObjectURL(blob),
      link = document.createElement("a");
    link.href = url;
    link.download = `roxy-final-cut-${new Date().toISOString().slice(0, 10)}.json`;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    toast("Backup exported.");
  }
  async function resolveConflict(useLocal) {
    try {
      const remote = await api("GET");
      if (!useLocal && remote.payload && !validProfile(remote.payload)) {
        toast(
          "That account save belongs to a different game version. Export your device backup first.",
        );
        return;
      }
      if (!useLocal && remote.payload) {
        try {
          localStorage.setItem(
            storageKey + "-conflict-backup",
            JSON.stringify(profile),
          );
        } catch {}
        profile = audioDefaults(remote.payload);
        dirty = false;
        music.setEnabled(!!profile.settings.music);
      }
      revision = remote.revision;
      conflict = false;
      saveText = useLocal ? "Using this device’s take…" : "Account take loaded";
      localWrite();
      closeModal();
      if (useLocal) {
        save();
        await push();
      }
      screen === "game" ? renderGame() : renderHome();
      showPending();
    } catch {
      toast("Account unavailable. Your device backup is safe.");
    }
  }
  function saveMenu() {
    openModal(
      "Keep your place in the story.",
      `<div class="eyebrow">SAVE & ACCOUNT</div><p id="modal-save-status">${esc(saveText)}</p><p>${config.userId ? "Your Roxy account stores one active take and your festival history. Saves sync automatically after your actions." : "Guest progress is stored in this browser. Log in to your Roxy account for cloud saves across devices. Export a backup before clearing browser data."}</p>${!config.userId && config.loginUrl ? `<p><a href="${esc(config.loginUrl)}">Log in to Roxy →</a></p><p class="subnote">After logging in, import a guest backup to continue that take on your account.</p>` : ""}${conflict ? '<p class="rare">Another tab or device has a different take. Export a backup, then choose which version to use.</p><button id="keep-local">Use this device’s take</button> <button id="load-remote">Load account take</button>' : ""}<div class="options"><button id="export"><b>Export backup</b><small>Download your take and history as a small save file.</small></button><button id="import"><b>Import backup</b><small>Restore an exported Final Cut save.</small></button></div><input class="hide" type="file" id="import-file" accept="application/json,.json">`,
      [
        {
          label: "Save now",
          action: async () => {
            if (conflict) {
              toast("Choose which take to keep first.");
              return;
            }
            save();
            await push();
            if (conflict) {
              saveMenu();
              return;
            }
            const el = $("#modal-save-status");
            if (el) el.textContent = saveText;
            toast(config.userId ? saveText : "Saved on this device.");
          },
        },
        {
          label: "Back to the game",
          primary: true,
          action: () => {
            closeModal();
            showPending();
          },
        },
      ],
    );
    $("#export").onclick = exportBackup;
    $("#import").onclick = () => $("#import-file").click();
    $("#import-file").onchange = async (ev) => {
      const file = ev.target.files[0];
      if (!file) return;
      try {
        if (file.size > 512000) throw new Error("Save too large");
        const p = JSON.parse(await file.text());
        if (!validProfile(p))
          throw new Error("Not a compatible Final Cut save");
        openModal(
          "Restore this take?",
          `<p>Your current device save will be replaced with scene ${p.run?.floor || 1}. Export your current take first if you want to keep both.</p>`,
          [
            { label: "Cancel", action: closeModal },
            {
              label: "Restore backup",
              primary: true,
              action: () => {
                combatEffects=[];
                profile = audioDefaults(p);
                music.setEnabled(!!profile.settings.music);
                archiveRun();
                closeModal();
                save();
                target = null;
                armed = null;
                renderHome();
                toast("Backup restored.");
              },
            },
          ],
        );
      } catch (e) {
        toast(e.message || "Unable to read that save.");
      }
    };
    if ($("#keep-local"))
      $("#keep-local").onclick = () => resolveConflict(true);
    if ($("#load-remote"))
      $("#load-remote").onclick = () => resolveConflict(false);
  }
  function toast(text) {
    $(".toast")?.remove();
    const el = document.createElement("div");
    el.className = "toast";
    el.setAttribute("role", "status");
    el.textContent = text;
    document.body.appendChild(el);
    setTimeout(() => el.remove(), 4200);
  }
  function beep(type = "step") {
    if (!profile.settings.sound) return;
    try {
      audio = audio || new (window.AudioContext || window.webkitAudioContext)();
      if (audio.state === "suspended") audio.resume();
      const o = audio.createOscillator(),
        g = audio.createGain();
      o.type = "triangle";
      o.frequency.value = type === "hurt" ? 110 : type === "scene" ? 660 : 240;
      g.gain.setValueAtTime(0.025, audio.currentTime);
      g.gain.exponentialRampToValueAtTime(0.001, audio.currentTime + 0.1);
      o.connect(g);
      g.connect(audio.destination);
      o.start();
      o.stop(audio.currentTime + 0.1);
    } catch {}
  }
  const heldInput=window.FinalCutInput.create(d=>!!move(d)?.ok,()=>{
    const s=profile.run; if(modal||screen!=="game"||!s||s.ended||s.pending||document.hidden)return false;
    return true;
  });
  const qInput=window.FinalCutInput.holdAction(skill,()=>{if(!modal&&screen==="game"&&!profile.run?.ended)spellbook();});
  document.addEventListener("pointerdown",()=>{qInput.cancel();heldInput.stop();});
  document.addEventListener("keyup",ev=>{if(ev.key.toLowerCase()==="q")qInput.up();else heldInput.up();});
  window.addEventListener("blur",()=>{heldInput.stop();qInput.cancel();});
  document.addEventListener("keydown",ev=>{
    cancelWalk();
    if(modal)return;
    const el=document.activeElement,k=ev.key.toLowerCase();
    if(screen==="home") {
      if(el?.matches("[data-class]")) {
        const cards=$$("[data-class]"),i=cards.indexOf(el),d={arrowup:-1,arrowleft:-1,arrowdown:1,arrowright:1}[k];
        if(d){ev.preventDefault();if(!ev.repeat){const next=cards[(i+d+cards.length)%cards.length];next.click();next.focus();}return;}
        if(k==="enter"){ev.preventDefault();if(!ev.repeat){el.click();$("#difficulty").focus();}return;}
        if(k==="escape"){ev.preventDefault();$("#hero-start").focus();return;}
      }
      if(el?.id==="difficulty"&&k==="enter"){ev.preventDefault();if(!ev.repeat)$("#new-run").focus();return;}
      menuKey(ev,app);return;
    }
    if(k==="t"&&ev.shiftKey&&config.canTest&&testingEnabled){ev.preventDefault();if(!ev.repeat)testingMenu();return;}
    if(k==="i"){ev.preventDefault();qInput.cancel();heldInput.stop();if(!ev.repeat)inventoryMenu();return;}
    if(k==="escape"||k==="m") {
      ev.preventDefault();qInput.cancel();heldInput.stop();
      if(!ev.repeat)gameMenu();return;
    }
    if(["INPUT","SELECT","TEXTAREA","BUTTON","A","SUMMARY"].includes(el?.tagName)) {menuKey(ev,app);return;}
    const dirs={arrowup:"up",w:"up",arrowdown:"down",s:"down",arrowleft:"left",a:"left",arrowright:"right",d:"right"};
    if(k==="q") {ev.preventDefault();heldInput.stop();qInput.down(ev.repeat);return;}
    qInput.cancel();
    if(dirs[k]) {ev.preventDefault();heldInput.down(dirs[k],ev.repeat);}
    else if([" ",".","h","e","tab"].includes(k)) {
      ev.preventDefault();if(ev.repeat)return;
      if(k==="tab") {
        const s=profile.run,v=E.visible(s),enemies=s.enemies.filter(e=>v.has(E.index(s,e.x,e.y)));
        const i=enemies.findIndex(e=>e.id===target),d=ev.shiftKey?-1:1;
        target=enemies[(i+d+enemies.length)%enemies.length]?.id||null;updateTarget();draw();
      } else if(k==="e")useStairs();
      else action({type:k==="h"?"potion":"wait"});
    }
  });
  window.addEventListener("resize", () => resizeCanvas());
  window.addEventListener("online", () => push());
  document.addEventListener("visibilitychange", () => {
    cancelWalk();
    heldInput.stop();
    qInput.cancel();
    music.setHidden(document.hidden);
    if (document.visibilityState === "hidden") {
      localWrite();
      push();
    }
  });
  window.addEventListener("pagehide", localWrite);
  window.addEventListener("storage", (ev) => {
    if (ev.key === storageKey && config.userId) {
      conflict = true;
      saveText = "Another tab changed this save · open Save to choose";
      saveLabel();
    }
  });
  setInterval(() => {
    if (
      screen === "game" &&
      !document.hidden &&
      !modal &&
      !matchMedia("(prefers-reduced-motion: reduce)").matches
    ) {
      frame++;
      draw();
    }
  }, 650);
  function resumeMusic() { if(profile.settings.music)music.setEnabled(true); }
  document.addEventListener("pointerdown",resumeMusic,{once:true});
  document.addEventListener("keydown",resumeMusic,{once:true});
  window.addEventListener("blur",()=>music.setHidden(true));
  window.addEventListener("focus",()=>music.setHidden(document.hidden));
  if(profile.run)progressRecord(profile.run);
  if(archiveRun())save();
  renderHome();
  if (dirty && !conflict) push();
  // Read-only snapshot for automated QA and support; gameplay uses the same public engine API.
  window.FinalCutApp = {
    snapshot: () =>
      JSON.parse(
        JSON.stringify({
          profile,
          revision,
          dirty,
          conflict,
          screen,
          saveText,
        }),
      ),
    validateProfile: validProfile,
  };
})();
