/* Original Final Cut score: a quiet, eight-bar chip-noir loop. No recordings or samples. */
(function (root) {
  "use strict";
  const melody = [
    74,0,77,81,79,77,76,0, 74,0,69,72,74,0,0,0,
    77,0,81,84,82,81,79,0, 77,76,74,72,69,0,0,0,
    70,0,74,77,76,74,72,0, 69,0,72,76,79,0,77,76,
    74,0,77,81,79,76,72,0, 73,76,79,81,76,73,69,0,
  ];
  const bass = [38,38,41,41,34,33,38,33];
  const frequency = note => 440 * 2 ** ((note - 69) / 12);
  function create(AudioContext, timers = {setInterval:(fn,ms)=>setInterval(fn,ms), clearInterval:id=>clearInterval(id)}) {
    let ctx, master, timer, next = 0, step = 0, enabled = false, hidden = false, floor = 1;
    const voices = new Set();
    function tone(note, when, duration, type, volume) {
      if (!note) return;
      const o = ctx.createOscillator(), g = ctx.createGain();
      o.type = type; o.frequency.value = frequency(note);
      g.gain.setValueAtTime(0, when);
      g.gain.linearRampToValueAtTime(volume, when + 0.008);
      g.gain.exponentialRampToValueAtTime(0.0001, when + duration);
      o.connect(g); g.connect(master); voices.add(o);
      o.onended = () => { voices.delete(o); o.disconnect(); g.disconnect(); };
      o.start(when); o.stop(when + duration + 0.02);
    }
    function tick() {
      if (!enabled || hidden || ctx.state !== "running") return;
      const beat = (floor % 5 === 0 ? 60/112 : 60/100) / 2;
      if (next < ctx.currentTime) next = ctx.currentTime + 0.03;
      const transpose = floor > 10 ? -2 : floor > 5 ? 2 : 0;
      while (next < ctx.currentTime + 0.18) {
        tone(melody[step % 64] ? melody[step % 64] + transpose : 0, next, beat * 0.70, "square", 0.065);
        if (step % 2 === 0) tone(bass[Math.floor(step/8)%8]+transpose, next, beat*1.5,"triangle",0.15);
        if (step % 4 === 2) tone(50+transpose,next,0.045,"triangle",0.035);
        step++; next += beat;
      }
    }
    function silence() {
      if (timer !== undefined) timers.clearInterval(timer);
      timer = undefined;
      for (const o of voices) { try { o.stop(); } catch {} }
      voices.clear();
    }
    async function update() {
      if (!enabled || hidden) { silence(); return; }
      try {
        ctx ||= new AudioContext();
        if (!master) { master=ctx.createGain(); master.gain.value=0.24; master.connect(ctx.destination); }
        await ctx.resume();
        if (!enabled || hidden) return;
        if (timer === undefined) { next=ctx.currentTime+0.03; tick(); timer=timers.setInterval(tick,80); }
      } catch { silence(); }
    }
    return {
      setEnabled(value) { enabled=!!value; return update(); },
      setScene(value) { floor=value; },
      setHidden(value) { hidden=!!value; return update(); },
      status() { return {enabled, playing:timer!==undefined, voices:voices.size, step}; },
    };
  }
  const api={create,melody,bass,frequency};
  if(typeof module!=="undefined"&&module.exports) module.exports=api;
  else root.FinalCutMusic=api;
})(typeof window!=="undefined"?window:globalThis);
