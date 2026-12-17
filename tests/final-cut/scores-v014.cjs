"use strict";
const E=require('../../includes/modules/arcade/final-cut/engine.js'),fs=require('node:fs'),assert=require('node:assert/strict');let checks=0;const check=(v,m)=>{assert.ok(v,m);checks++;},copy=x=>JSON.parse(JSON.stringify(x)),cases=[];
for(const rules of [1,2,3,4])for(const won of [false,true])for(const difficulty of ['matinee','standard','premiere']){
 const s=E.create('scream',101,difficulty,rules);s.ended=true;s.won=won;s.kills=won?30:3;s.bosses=won?3:0;s.turn=won?900:12;s.floor=s.deepest=won?15:1;
 if(rules>=3)s.sceneResults=won?Array.from({length:15},(_,i)=>({floor:i+1,turns:60,kills:2,boss:(i+1)%5===0})):[];
 const base=won?3000+2250+6000+(rules>=3?14400:0)+5000:300,multiplier={matinee:1,standard:2,premiere:3.5}[difficulty];
 check(E.score(s)===base*multiplier,'exact multiplier applies to kills, bosses, scenes, pace and victory');check(E.scoreRecord(s).scoringVersion===2,'records carry scoring version');cases.push({run:s,record:E.scoreRecord(s)});
}
for(const difficulty of ['matinee','standard','premiere']){const s=E.create('noir',1,difficulty);s.kills=1;check(E.score(s)==={matinee:100,standard:200,premiere:350}[difficulty],'one kill has explicit difficulty points');s.unscoredKills=1;check(E.score(s)===0,'capped kills remain unscored at every multiplier');s.ended=true;check(E.scoreRecord(s).score===0,'zero-score deaths remain valid');}
{
 const records=['matinee','standard','premiere'].map((difficulty,i)=>({runId:'old'+i,classId:'scream',difficulty,score:1000,kills:10,turns:50,floor:1,cleared:0,won:false})),p={version:1,run:null,settings:{sound:false,music:false},meta:{runs:3,victories:0,bestFloor:1,stars:0,recorded:records.map(r=>r.runId),records,recentRuns:copy(records),classStats:Object.fromEntries(records.map(r=>['scream:'+r.difficulty,{runs:1,wins:0,bestFloor:1,bestCleared:0,bestScore:1000,fastestWin:0}]))}};
 const before=JSON.stringify(p),m=E.migrateScores(p);check(JSON.stringify(p)===before,'migration does not mutate input backups');check(m.meta.records.map(r=>r.score).join(',')==='1000,2000,3500','existing scores adjusted by their difficulty');check(m.meta.recentRuns.map(r=>r.score).join(',')==='1000,2000,3500','recent deaths adjusted too');check(m.meta.classStats['scream:premiere'].bestScore===3500,'class bests use same scale');check(JSON.stringify(E.migrateScores(m))===JSON.stringify(m),'migration is idempotent');check(m.meta.recorded.join(',')===p.meta.recorded.join(',')&&m.meta.runs===3,'migration does not duplicate results or progression');
 const mixed=copy(p);mixed.meta.records[1]={...mixed.meta.records[1],score:2000,scoringVersion:2};check(E.migrateScores(mixed).meta.records[1].score===2000,'mixed old and new records do not double-scale');
 fs.writeFileSync('output/final-cut/qa-v014-score-history.json',JSON.stringify(p));
}
fs.writeFileSync('output/final-cut/v014-score-cases.json',JSON.stringify(cases));console.log(JSON.stringify({checks,failures:0}));
