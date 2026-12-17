"use strict";
const assert=require("node:assert/strict"),E=require("../../includes/modules/arcade/final-cut/engine.js");
let checks=0;const check=(v,m)=>{assert.ok(v,m);checks++;},clone=s=>JSON.parse(JSON.stringify(s));
function step(s,a){const r=E.act(s,a);check(r.ok,JSON.stringify(a)+": "+r.reason);check(E.valid(s),"valid active and stored floor after action");return r;}
function stand(s,type){const p=s.objects.find(o=>o.type===type);assert.ok(p,type);s.player.x=p.x;s.player.y=p.y;}
const s=E.create("scream",701);check(s.rules===4&&E.valid(s),"new persistent take validates");
const badMove=JSON.stringify(s);check(!E.act(s,{type:"ascend"}).ok&&JSON.stringify(s)===badMove,"first floor has no upstairs and failed travel is free");
s.enemies=[];s.gold=500;s.hp-=18;s.mp=3;
const shop={type:"concession",...s.entry,sold:[],item:{slot:"weapon",name:"Echo Microphone",effect:"echo",power:2,rarity:"Studio"}};s.objects.push(shop);
step(s,{type:"buy",choice:"tonic"});const potions=s.potions,gold=s.gold;stand(s,"exit");step(s,{type:"descend"});
check(s.deepest===2&&s.floors.length===1&&s.sceneResults.length===1,"descending stores room and clears scene exactly once");
const floor2=clone({grid:s.grid,objects:s.objects,enemies:s.enemies,rooms:s.rooms}),rng=s.rng,hp=s.hp,mp=s.mp;
step(s,{type:"ascend"});check(s.floor===1&&s.deepest===2,"return upstairs keeps deepest progress");check(s.hp===hp&&s.mp===mp&&s.rng===rng,"return grants no health, focus or RNG reroll");
check(s.potions===potions&&s.gold===gold,"inventory travels with the hero");
stand(s,"concession");const before=JSON.stringify(s);check(!E.act(s,{type:"buy",choice:"tonic"}).ok&&JSON.stringify(s)===before,"sold stock stays sold after returning");
step(s,{type:"buy",choice:"soda"});check(s.mp===mp+8,"remaining concession stock can be purchased on revisit");
const score=E.score(s),floor1Turns=s.sceneTurns;stand(s,"exit");step(s,{type:"descend"});
check(JSON.stringify({grid:s.grid,objects:s.objects,enemies:s.enemies,rooms:s.rooms})===JSON.stringify(floor2),"room layout, loot and paused enemies restore exactly");
check(s.rng===rng,"stored floors do not regenerate or roll loot");check(s.sceneResults.length===1&&s.sceneResults[0].turns===floor1Turns+1&&E.score(s)<=score,"return never duplicates clear bonus; travel reduces pace");
const inventory=[s.hp,s.mp,s.potions,s.gold,s.stars,s.kills,s.bosses];
for(let i=0;i<8;i++){step(s,{type:"ascend"});step(s,{type:"descend"});}
check(JSON.stringify(inventory)===JSON.stringify([s.hp,s.mp,s.potions,s.gold,s.stars,s.kills,s.bosses]),"stair loops cannot farm recovery, supplies, kills or stars");
check(E.valid(clone(s)),"full save roundtrip keeps persistent floors");
for(const mutate of [r=>r.floors.push(clone(r.floors[0])),r=>r.floors[0].grid.pop(),r=>r.floors[0].objects[0].type="hack",r=>r.floors[0].floor=r.floor,r=>r.floors[0].sceneTurns++,r=>r.floors[0].nested={},r=>r.deepest=16]){const b=clone(s);mutate(b);check(!E.valid(b),"malformed stored floor rejected");}
// A departing attack resolves before travel, rather than being erased by it.
const danger=E.create("noir",702);danger.enemies=[];stand(danger,"exit");danger.hp=1;danger.enemies.push({id:"danger",kind:"shade",name:"Exit guard",...danger.player,hp:20,maxHp:20,atk:30,range:1,xp:0,boss:false,alert:true,intent:{label:"Strike",tiles:[{x:danger.player.x,y:danger.player.y}],delay:0},stun:0,phase:0,armor:0,summoned:false});
step(danger,{type:"descend"});check(danger.ended&&danger.floor===1&&danger.deepest===1,"stairs do not cancel lethal marked attacks");
// A living boss still seals downstairs; its damage persists across a retreat.
const boss=E.create("stunt",703);boss.enemies=[];
for(let f=1;f<5;f++){boss.enemies=[];stand(boss,"exit");step(boss,{type:"descend"});}
const enemy=boss.enemies.find(e=>e.boss);enemy.hp-=17;const bossHP=enemy.hp;stand(boss,"exit");const sealed=JSON.stringify(boss);check(!E.act(boss,{type:"descend"}).ok&&JSON.stringify(boss)===sealed,"living boss seals down stairs without charging a turn");
stand(boss,"upstairs");step(boss,{type:"ascend"});step(boss,{type:"descend"});check(boss.enemies.find(e=>e.boss).hp===bossHP,"retreat cannot reset boss damage");
// Spending each floor once produces a large, valid serialized save.
const long=E.create("noir",704);
for(let f=1;f<15;f++){long.enemies=[];stand(long,"exit");step(long,{type:"descend"});}
check(long.floors.length===14&&E.valid(clone(long)),"all fifteen floors serialize and validate");
const bytes=Buffer.byteLength(JSON.stringify(long));check(bytes>50000&&bytes<450000,"fifteen-floor save fits the bounded account payload");
{
 const s=E.create("scream",705);s.grid.fill(1);s.enemies=[];s.player={x:10,y:10,shield:0};s.mp=10;s.hp=20;
 const boss={id:"combo",kind:"boss",name:"Boss control test",x:11,y:10,hp:500,maxHp:500,atk:1,range:1,xp:0,boss:true,alert:true,intent:null,stun:0,phase:0,armor:0,summoned:false};s.enemies.push(boss);
 step(s,{type:"skill"});check(boss.stun===1&&s.mp===6,"Scream keeps a brief one-follow-up boss stun");
 step(s,{type:"move",dx:1,dy:0});check(s.mp===9&&s.hp===21&&boss.stun===0,"a successful controlled melee earns three focus and one health");
 const focus=s.mp;step(s,{type:"move",dx:1,dy:0});check(s.mp===focus,"ordinary melee cannot earn control focus");
 const before=s.mp;step(s,{type:"skill"});step(s,{type:"move",dx:1,dy:0});check(s.mp===before-1,"boss control cycle always spends net focus; no infinite refund");
 const legacy=E.create("scream",705,"standard",3);legacy.grid.fill(1);legacy.enemies=[{...boss,hp:500,stun:1,x:legacy.player.x+1,y:legacy.player.y}];legacy.mp=0;E.act(legacy,{type:"move",dx:1,dy:0});check(legacy.mp===2,"earlier takes keep their previous follow-up reward");
}
{
 const hard=E.create("scream",706,"premiere");hard.grid.fill(1);hard.player={x:10,y:10,shield:0};hard.mp=10;hard.enemies=[{id:"hard",kind:"boss",name:"Premiere boss",x:11,y:10,hp:500,maxHp:500,atk:1,range:1,xp:0,boss:true,alert:true,intent:null,stun:0,phase:0,armor:0,summoned:false}];
 step(hard,{type:"skill"});step(hard,{type:"move",dx:1,dy:0});check(hard.mp===8,"Premiere control keeps its tighter two-focus refund");
 const normal=E.create("noir",706),premiere=E.create("noir",706,"premiere");check(premiere.enemies[0].maxHp===Math.ceil(normal.enemies[0].maxHp*1.06),"new hard mode uses the smaller enemy health bonus");
}
console.log(JSON.stringify({checks,storedFloors:long.floors.length,saveBytes:bytes,failures:0}));
