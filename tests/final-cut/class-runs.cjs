"use strict";
// Selected completion witnesses prove viable builds; the unselected matrix measures outcomes.
const assert=require("node:assert/strict"),fs=require("node:fs"),path=require("node:path");
const E=require("../../includes/modules/arcade/final-cut/engine.js"),{simulate}=require("./balance.cjs");
const cases=[
  [
    "stunt",
    3201,
    "matinee"
  ],
  [
    "illusion",
    3201,
    "matinee"
  ],
  [
    "noir",
    3201,
    "matinee"
  ],
  [
    "scream",
    3201,
    "matinee"
  ],
  [
    "director",
    3201,
    "matinee"
  ],
  [
    "stunt",
    3202,
    "standard"
  ],
  [
    "illusion",
    3201,
    "standard"
  ],
  [
    "noir",
    3201,
    "standard"
  ],
  [
    "scream",
    6201,
    "standard"
  ],
  [
    "director",
    3201,
    "standard"
  ],
  [
    "stunt",
    3201,
    "premiere"
  ],
  [
    "illusion",
    3208,
    "premiere"
  ],
  [
    "noir",
    6202,
    "premiere"
  ],
  [
    "scream",
    6201,
    "premiere"
  ],
  [
    "director",
    3203,
    "premiere"
  ]
],results=[];
let actions=0;
for(const [id,seed,difficulty] of cases){
 const run=simulate(E,{id,seed,difficulty,style:"tactical",record:true,maxTurns:2400});
 assert.ok(run.won,id+" "+difficulty+" completes");assert.equal(run.bosses,3);
 const replay=E.create(id,seed,difficulty);
 for(const action of run.replay){assert.ok(E.act(replay,action).ok,"legal recorded action");assert.ok(E.valid(replay),"valid resulting state");actions++;}
 assert.ok(replay.won&&replay.ended&&replay.bosses===3,"independent replay wins");
 assert.equal(replay.sceneResults.length,15);assert.equal(replay.sceneResults.reduce((n,r)=>n+r.turns,0),replay.turn,"scene turn totals match run");
 assert.equal(replay.sceneResults.reduce((n,r)=>n+r.kills,0),replay.kills,"scene kills match run without summoned farming");
 results.push({id,seed,difficulty,turns:replay.turn,hp:replay.hp,score:E.score(replay),gear:replay.equip});
}
fs.mkdirSync(path.resolve(__dirname,"../../output/final-cut"),{recursive:true});
fs.writeFileSync(path.resolve(__dirname,"../../output/final-cut/class-completion-witnesses-v03.json"),JSON.stringify(results,null,2));
console.log(JSON.stringify({victories:results.length,bossesDefeated:results.length*3,replayedLegalActions:actions,classes:results.map(({gear,...r})=>r)},null,2));
