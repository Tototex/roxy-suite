'use strict';
const fs = require('node:fs');
const path = require('node:path');
const E = require('../../includes/modules/arcade/final-cut/engine.js');
const {simulate} = require('./balance.cjs');
const outDir = path.resolve(__dirname, '../../output/final-cut');
fs.mkdirSync(outDir, {recursive:true});
const classes = ['stunt','illusion','noir','scream','director'];
const difficulties = ['matinee','standard','premiere'];
const runs=[];
for (const difficulty of difficulties) for (const id of classes) for(let n=1;n<=5;n++) {
  const seed=14000+n;
  const r=simulate(E,{id,seed,difficulty,style:'tactical',record:true,maxTurns:2400});
  runs.push(r);
  console.log(`${id} ${difficulty} #${n}: ${r.won?'WIN':r.ended?'DEAD':'TIMEOUT'} floor=${r.floor} turns=${r.turns} hp=${r.hp} bosses=${r.bosses} actions=${r.replay.length}`);
}
const groups=[];
for(const difficulty of difficulties) for(const id of classes) {
 const rs=runs.filter(r=>r.difficulty===difficulty&&r.id===id);
 const deaths=rs.filter(r=>r.ended&&!r.won);
 groups.push({id,difficulty,attempts:rs.length,wins:rs.filter(r=>r.won).length,deaths:deaths.length,timeouts:rs.filter(r=>!r.ended).length,deathFloors:deaths.map(r=>({seed:r.seed,floor:r.floor,turn:r.turns})),meanFloor:+(rs.reduce((a,r)=>a+r.floor,0)/rs.length).toFixed(2),meanTurns:Math.round(rs.reduce((a,r)=>a+r.turns,0)/rs.length),meanHp:Math.round(rs.reduce((a,r)=>a+r.hp,0)/rs.length),floors:rs.map(r=>r.floor)});
}
// Reconstruct one complete matinee win for every class, checking saves at
// floors 5, 10, 15 and after JSON serialization, plus state validity per action.
const validations=[];
for(const id of classes){
 const run=runs.find(r=>r.id===id&&r.difficulty==='matinee'&&r.won);
 if(!run)throw new Error(`No winning replay to validate for ${id}`);
 const s=E.create(id,run.seed,run.difficulty),checkpoints=[],invalid=[];
 let lastFloor=s.floor;
 for(const a of run.replay){
   const result=E.act(s,a);
   if(!result.ok||!E.valid(s))invalid.push({turn:s.turn,action:a,reason:result.reason||'E.valid rejected the state'});
   if(s.floor!==lastFloor){lastFloor=s.floor;if([5,10,15].includes(s.floor)){const roundTrip=JSON.parse(JSON.stringify(s));checkpoints.push({floor:s.floor,turn:s.turn,valid:E.valid(roundTrip)});}}
 }
 const finalRoundTrip=JSON.parse(JSON.stringify(s));
 validations.push({id,seed:run.seed,actions:run.replay.length,invalidActions:invalid.length,checkpoints,final:{floor:s.floor,won:s.won,valid:E.valid(finalRoundTrip)}});
}
const replayAudit={runsChecked:0,actionsChecked:0,invalidActions:0,invalidStates:0,composureStunAttempts:0};
for(const run of runs){
 const s=E.create(run.id,run.seed,run.difficulty);replayAudit.runsChecked++;
 for(const a of run.replay){
   const boss=s.enemies.find(e=>e.boss);
   if(boss?.stunWard&&((a.type==='skill'&&['scream','director'].includes(run.id))||(a.type==='spell'&&a.spell==='freeze'&&a.target===boss.id)))replayAudit.composureStunAttempts++;
   const action=E.act(s,a);replayAudit.actionsChecked++;
   if(!action.ok)replayAudit.invalidActions++;
   if(!E.valid(s))replayAudit.invalidStates++;
 }
}
const result={engine:'rules4',driver:'balance.cjs tactical fog-limited scripted player; pickup and UI-visible telegraph handling updated',nPerClassDifficulty:5,groups,validations,replayAudit,runs};
fs.writeFileSync(path.join(outDir,'luna-v014-playtests.json'),JSON.stringify(result,null,2));
