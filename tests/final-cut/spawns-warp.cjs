"use strict";
const assert=require("node:assert/strict"),fs=require("node:fs"),E=require("../../includes/modules/arcade/final-cut/engine.js");let checks=0;
const check=(v,m)=>{assert.ok(v,m);checks++;},copy=s=>JSON.parse(JSON.stringify(s));
function clean(seed=990){const s=E.create("noir",seed);s.enemies=[];s.objects=s.objects.filter(o=>["exit","upstairs"].includes(o.type));return s;}
function foe(s,extra={}){const e={id:"grind-qa",kind:"shade",name:"Test foe",x:s.player.x+1,y:s.player.y,hp:1,maxHp:1,atk:1,range:1,xp:100,boss:false,alert:false,stun:2,phase:0,intent:null,armor:0,summoned:false,...extra};s.grid[e.y*s.w+e.x]=1;s.enemies.push(e);return e;}
function act(s,a){const r=E.act(s,a);check(r.ok,"focused action succeeds: "+(r.reason||a.type));check(E.valid(s),"save remains valid after focused action");return r;}
{
 const s=clean();s.reinforcements=[{floor:1,turns:0,next:10,serial:0}];
 for(let i=0;i<9;i++)act(s,{type:"wait"});check(!s.enemies.length,"first reinforcement waits for scheduled turn");
 const vis=E.visible(s),hp=s.hp,r=act(s,{type:"wait"}),e=s.enemies[0];check(e?.reinforcement&&E.dist(e,s.player)>=6&&!vis.has(E.index(s,e.x,e.y)),"spawn is distant and outside sight");
 check(s.hp===hp&&!e.intent,"new reinforcement cannot attack on arrival");check(!r.effects.some(f=>f.key==="reinforcement"),"arrival has no intrusive warning event");
 check(s.reinforcements[0].next-10>=10&&s.reinforcements[0].next-10<=30,"next interval stays within 10 to 30 turns");
}
for(let seed=1;seed<=8;seed++){
 const s=clean(seed),spawns=[];s.hp=s.maxHp=10000;
 for(let t=1;t<=100;t++){const r=E.act(s,{type:"wait"});if(s.enemies.some(e=>e.reinforcement)){spawns.push(t);s.enemies=[];}}
 check(spawns.length>=3,"single-floor timer produces repeated arrivals");check(spawns.every((t,i)=>t-(spawns[i-1]||0)>=10&&t-(spawns[i-1]||0)<=30),"all measured spawn intervals bounded");
}
{
 const s=clean(13);for(let n=0;n<8;n++)E.act(s,{type:"wait"});const saved=copy(s);
 for(let n=0;n<25;n++){E.act(s,{type:"wait"});E.act(saved,{type:"wait"});}
 check(JSON.stringify(s)===JSON.stringify(saved),"save/reload preserves schedule, random sequence and enemies");
}
{
 const s=clean();E.act(s,{type:"wait"});const before=JSON.stringify(s.reinforcements);
 act(s,{type:"equipSpell",spell:"skill"});s.pending={type:"loot",item:{slot:"weapon",name:"Test prop",rarity:"Studio",power:1}};act(s,{type:"choose",choice:"store"});act(s,{type:"dropItem",index:0});check(JSON.stringify(s.reinforcements)===before,"free menus, loot and drop actions never tick the clock");
 const exit=s.objects.find(o=>o.type==="exit");s.player.x=exit.x;s.player.y=exit.y;act(s,{type:"descend"});const first=copy(s.reinforcements.find(c=>c.floor===1));s.enemies=[];act(s,{type:"wait"});act(s,{type:"ascend"});check(JSON.stringify(s.reinforcements.find(c=>c.floor===1))===JSON.stringify(first),"offscreen floor clock pauses through visit and return stairs");
 act(s,{type:"wait"});check(s.reinforcements.find(c=>c.floor===1).turns===first.turns+1,"returned floor resumes its old clock");
}
{
 const s=clean();s.reinforcements=[{floor:1,turns:9,next:10,serial:8}];for(let i=0;i<8;i++)foe(s,{id:"cap-"+i,x:s.player.x,y:s.player.y,reinforcement:true,stun:100});
 E.act(s,{type:"wait"});check(s.enemies.length===8&&s.reinforcements[0].next>10,"eight surviving reinforcements cap crowding and reschedule");
}
for(const reinforcement of [false,true]){
 const s=clean();s.level=E.rewardCap(1);const e=foe(s,{reinforcement}),gold=s.gold,xp=s.xp,score=E.score(s),potions=s.potions;
 act(s,{type:"skill",target:e.id});check(s.gold===gold&&s.xp===xp&&s.potions===potions&&!s.pending,"at-cap normal kills have no XP/gold/loot");check(s.kills===1&&s.unscoredKills===1&&E.score(s)===score,"defeats still count but cannot farm score after cutoff");
}
{
 const s=clean();s.xp=21;const e=foe(s);act(s,{type:"skill",target:e.id});check(s.pending?.type==="talent","XP near cap still gives earned level-up");
 act(s,{type:"choose",choice:"power"});check(s.level===E.rewardCap(1)&&s.xp===0,"large XP reward is clamped to cap with no overflow leveling");
 const boss=clean();boss.level=E.rewardCap(1);const b=foe(boss,{boss:true,kind:"boss",xp:22});act(boss,{type:"skill",target:b.id});check(boss.bosses===1&&boss.gold>0&&boss.objects.some(o=>o.type==="chest")&&boss.xp>=0,"one-time boss milestone rewards survive grind cutoff");
}
{
 const old=clean();delete old.reinforcements;delete old.unscoredKills;check(E.valid(old),"earlier saves without new fields accepted");act(old,{type:"wait"});check(old.reinforcements.length===1,"old take lazily gains its active-floor timer");
 const base=clean();for(const value of [null,[{floor:1,turns:0,next:31,serial:0}],[{floor:1,turns:3,next:3,serial:0}],[{floor:1,turns:0,next:10,serial:0},{floor:1,turns:0,next:10,serial:0}]]){const b=copy(base);b.reinforcements=value;check(!E.valid(b),"malformed or duplicated floor clocks rejected");}
 const b=copy(base);b.unscoredKills=1;check(!E.valid(b),"unscored kill count cannot exceed total kills");
}
for(const c of E.CLASSES)for(const floor of [1,5,10,15])for(const prepared of [false,true]){
 const s=E.create(c.id,990),original=JSON.stringify(s),r=E.warpForTesting(s,floor,{allowed:true,floor,runId:s.runId},prepared);
 check(r.ok&&E.valid(r.run)&&r.run.floor===floor&&r.run.practice,"warp creates valid separate test take for every class/boss");check(JSON.stringify(s)===original,"warp never mutates normal take");check(r.run.enemies.filter(e=>e.boss).length===(floor%5===0?1:0),"warp produces correct boss floor");
 if(!prepared)check(JSON.stringify(r.run.equip)===JSON.stringify(s.equip),"current-build warp keeps equipment");
 r.run.ended=true;check(E.scoreRecord(r.run).practice,"test result retains permanent practice marker");
}
{
 const s=clean();for(let floor=1;floor<=15;floor++)check(E.valid(E.warpForTesting(s,floor,{allowed:true,floor,runId:s.runId}).run),"all fifteen warp destinations valid");
 for(const floor of [0,16,1.5,"5"])check(!E.warpForTesting(s,floor,{allowed:true,floor,runId:s.runId}).ok,"invalid warp destination rejected");
 for(const permit of [null,{allowed:false,floor:5,runId:s.runId},{allowed:true,floor:5,runId:"different"}])check(!E.warpForTesting(s,5,permit).ok,"missing/mismatched warp permission rejected");
}
if(process.argv.includes("--fixtures")){
 const s=clean();s.reinforcements=[{floor:1,turns:9,next:10,serial:0}];const p={version:1,run:s,meta:{runs:0,bestFloor:0,victories:0,stars:0,recorded:[]},settings:{music:false,sound:false}};fs.writeFileSync("output/final-cut/qa-v09-spawn.json",JSON.stringify(p));
 const test=E.warpForTesting(s,10,{allowed:true,floor:10,runId:s.runId},true).run;
 fs.writeFileSync("output/final-cut/v9-cases.json",JSON.stringify({normal:p,test:{...p,run:test},capped:{...p,run:{...s,level:3,kills:1,sceneKills:1,unscoredKills:1,ended:true,hp:0}}}));
}
console.log(JSON.stringify({checks,failures:0,fullPlaythroughs:0}));
