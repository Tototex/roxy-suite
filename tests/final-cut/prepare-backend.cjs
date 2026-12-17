"use strict";
// Reproducible WordPress test inputs. Keep an existing browser-exported winning take.
const fs=require("node:fs"),E=require("../../includes/modules/arcade/final-cut/engine.js"),{simulate}=require("./balance.cjs");
const out="output/final-cut/";fs.mkdirSync(out,{recursive:true});
function profile(s){return {version:1,run:s,settings:{sound:false,music:true},meta:{runs:s.ended?1:0,bestFloor:s.floor,victories:s.won?1:0,stars:s.stars,recorded:s.ended?[s.runId]:[]}};}
fs.writeFileSync(out+"valid-profile.json",JSON.stringify(profile(E.create("stunt",120,"standard",2))));
const s=E.create("noir",81,"standard",3);s.ended=true;s.hp=0;s.turn=90;s.kills=3;
const p=profile(s);p.meta.records=[{runId:s.runId,classId:s.classId,difficulty:s.difficulty,score:E.score(s),kills:3,turns:90,floor:1,cleared:0,won:false}];p.meta.classStats={"noir:standard":{runs:1,wins:0,bestFloor:1,bestCleared:0,bestScore:300,fastestWin:0}};
fs.writeFileSync(out+"v3-profile.json",JSON.stringify(p));
if(!fs.existsSync(out+"v3-winner-profile.json")){
 const r=simulate(E,{id:"noir",seed:3201,difficulty:"standard",style:"tactical",record:true,maxTurns:2400}),w=E.create("noir",3201);
 for(const a of r.replay)if(!E.act(w,a).ok||!E.valid(w))throw Error("Invalid winning fixture");
 if(!w.won)throw Error("Winning fixture no longer completes");
 const q=profile(w);q.meta.records=[{runId:w.runId,classId:w.classId,difficulty:w.difficulty,score:E.score(w),kills:w.kills,turns:w.turn,floor:15,cleared:15,won:true}];
 fs.writeFileSync(out+"v3-winner-profile.json",JSON.stringify(q));
}
console.log("Legacy, rules3 and winning backend profiles prepared.");
