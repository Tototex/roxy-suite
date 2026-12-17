"use strict";
const assert=require("node:assert/strict"), Core=require("../../includes/modules/arcade/final-cut/engine.js");
const E={...Core,create:(id,seed,difficulty,rules=3)=>Core.create(id,seed,difficulty,rules)};
let checks=0;
const check=(v,m)=>{assert.ok(v,m);checks++;};
function arena(id="scream",floor=10){const s=E.create(id,83);s.floor=floor;s.grid.fill(1);s.objects=[];s.enemies=[];s.player={x:10,y:10,shield:0};return s;}
function foe(s,extra={}){const e={id:"test",kind:"shade",name:"Test",x:12,y:10,hp:150,maxHp:150,atk:12,range:1,xp:0,boss:false,alert:false,intent:null,stun:0,phase:0,armor:0,...extra};s.enemies.push(e);return e;}
function act(s,a){const r=E.act(s,a);check(r.ok,JSON.stringify(a)+": "+r.reason);check(E.valid(s),"valid state after legal action");return r;}
{
 const s=arena(),e=foe(s);s.mp=10;
 act(s,{type:"skill"});check(s.mp===6&&e.stun===2,"Scream leaves two follow-up moves after cast");
 act(s,{type:"move",dx:1,dy:0});check(e.stun===1,"closing one tile keeps final blow window");
 const hp=e.hp;act(s,{type:"move",dx:1,dy:0});check(hp-e.hp>=E.stats(s).atk+4,"stun follow-up increases damage");check(s.mp===8,"stun follow-up earns focus rather than idle waiting");
}
{
 const s=arena(),e=foe(s,{x:11,boss:true,kind:"boss"});s.mp=10;
 act(s,{type:"skill"});check(e.stun===1,"boss stun is one follow-up after cast");
 act(s,{type:"move",dx:1,dy:0});check(e.stun===0&&s.mp===8,"boss combo costs net focus");
}
{
 const s=arena("noir"),e=foe(s,{armor:10});s.mp=10;
 act(s,{type:"move",dx:0,dy:1});check(E.castCost(s,"skill")===3,"moving discounts aimed Deadeye");
 const hp=e.hp;act(s,{type:"skill",target:e.id});check(hp-e.hp===19,"aimed Deadeye ignores armor and adds four damage");check(s.mp===7,"actual shot consumes discounted cost");
 check(E.castCost(s,"skill")===4,"discount does not persist for repeated shots");
}
{
 const s=arena("noir"),shop={type:"concession",x:10,y:10,sold:[],item:{slot:"weapon",name:"Echo Microphone",effect:"echo",power:3,rarity:"Studio"}};s.objects=[shop];s.gold=200;s.mp=0;s.hp=10;s.potions=0;
 const turn=s.turn;act(s,{type:"buy",choice:"soda"});check(s.mp===8&&s.turn===turn+1,"soda consumes gold and one turn");check(s.objects.includes(shop),"stand remains after transaction");
 const snapshot=JSON.stringify(s);check(!E.act(s,{type:"buy",choice:"soda"}).ok,"soda cannot be bought twice");check(JSON.stringify(s)===snapshot,"failed purchase has no side effects");
 act(s,{type:"buy",choice:"tonic"});check(s.potions===2&&shop.sold.includes("tonic"),"tonic concession pack grants two tonics at the updated price");
 act(s,{type:"buy",choice:"prop"});check(s.pending?.item.effect==="echo","visible shop prop becomes normal comparison");act(s,{type:"choose",choice:"equip"});check(s.equip.weapon.effect==="echo","bought prop equips normally");
 act(s,{type:"wait"});check(s.objects.includes(shop),"waiting does not consume a concession stand");
 const bad=structuredClone(s);bad.objects[0].sold=["soda","soda"];check(!E.valid(bad),"duplicate stock rejected");
 const hostile=foe(s,{x:11,alert:true});check(!E.act(s,{type:"buy",choice:"tonic"}).ok,"shopping cannot bypass nearby alerted enemies");
 s.enemies=[];s.player.x=9;check(!E.act(s,{type:"buy",choice:"tonic"}).ok,"remote buying rejected");
}
for(const elite of ["projector","slasher"]){
 const s=arena("stunt"),e=foe(s,{elite,cooldown:0,range:elite==="projector"?6:1,alert:true,x:13});
 act(s,{type:"wait"});check(e.intent?.delay===1,"elite attack provides two-step warning");
 const hp=s.hp;act(s,{type:"move",dx:0,dy:1});act(s,{type:"move",dx:0,dy:1});check(s.hp===hp,"sidestepping avoids elite strike");check(e.cooldown===2,"elite has punishable recovery");
 act(s,{type:"move",dx:1,dy:0});check(e.cooldown===1&&!e.intent,"first recovery turn cannot strike");act(s,{type:"move",dx:1,dy:0});check(e.cooldown===0&&!e.intent,"second recovery turn cannot strike");
}
{
 const s=arena("noir"),e=foe(s,{kind:"ghoul",elite:"slasher",cooldown:0,x:12,y:11,alert:true});act(s,{type:"wait"});check(!e.intent,"Slasher does not inherit a hidden ghoul reach attack");
 const t=arena("noir"),projector=foe(t,{kind:"slime",elite:"projector",cooldown:0,x:13,alert:true,intent:{tiles:[{x:10,y:10}],label:"PROJECTOR BEAM"}});act(t,{type:"wait"});check(t.exposed===0&&projector.cooldown===2,"Projectionist beam has no hidden inherited slime debuff");
 const cover=arena("noir");foe(cover,{elite:"projector",cooldown:0,x:13,alert:true,intent:{tiles:[{x:10,y:10}],label:"PROJECTOR BEAM"}});cover.grid[E.index(cover,12,10)]=0;const hp=cover.hp;act(cover,{type:"wait"});check(cover.hp===hp,"opaque set walls block Projectionist damage even on a marked tile");
}
{
 const s=arena("stunt");foe(s,{x:11,hp:1,summoned:true});const before=E.score(s);act(s,{type:"move",dx:1,dy:0});check(s.kills===0&&E.score(s)===before,"summoned kills cannot farm score");
}
{
 const s=arena("stunt",1);s.objects=[{type:"exit",...s.player}];s.turn=100;s.kills=4;
 act(s,{type:"descend"});check(s.sceneResults[0].turns===100&&s.sceneResults[0].kills===4,"scene records capture legal elapsed turns and kills");
 check(E.score(s)===1440,"score rewards kills, clear and pace");
 s.turn+=500;check(E.score(s)===1440,"waiting cannot increase score or change completed scene pace");
}
let rare=0;
for(let seed=1;seed<=200;seed++){
 const s=E.create("noir",seed);s.floor=14;E.generate(s);check(E.valid(s),"generated late floor validates");
 check(s.objects.some(o=>o.type==="concession"),"pre-boss floor has a concession");
 const elites=s.enemies.filter(e=>e.elite);rare+=elites.length;check(elites.length<=1,"rare encounters limited to one special foe per floor");
}
check(rare>20&&rare<75,"special encounters remain uncommon across seeds");
const old=E.create("scream",12,"standard",2);check(old.rules===2&&E.valid(old)&&E.castCost(old,"skill")===5,"rules2 saves keep their previous class costs");
{
 const s=arena("stunt"),e=foe(s,{x:11});act(s,{type:"skill"});check(s.player.shield===6,"Stunt's current shield has a finite defensive budget");const hp=e.hp;act(s,{type:"move",dx:1,dy:0});check(hp-e.hp>=E.stats(s).atk+3,"Stunt's primed follow-up remains useful");
}
{
 const s=arena("illusion"),e=foe(s);act(s,{type:"skill",target:e.id});check(E.castCost(s,"spell","flare")===3,"Illusion's alternating spell receives focus discount");const hp=e.hp;act(s,{type:"spell",spell:"flare",target:e.id});check(hp-e.hp===19,"alternation adds five spell damage");check(E.castCost(s,"spell","flare")===4,"repeated learned spell does not retain alternation discount");
}
{
 const s=arena("director"),e=foe(s,{x:13});s.mp=10;act(s,{type:"skill"});check(e.stun===3,"Director gets three ordinary follow-up moves");act(s,{type:"move",dx:1,dy:0});act(s,{type:"move",dx:1,dy:0});const mp=s.mp;act(s,{type:"move",dx:1,dy:0});check(s.mp===mp+2,"Director can close two tiles and still earn control follow-up focus");
}
{
 const s=E.create("noir",404), before=JSON.stringify(s);check(s.quickSpell==="skill","new takes default Q to class ability");
 let r=E.act(s,{type:"equipSpell",spell:s.spells[0]});check(r.ok&&s.quickSpell===s.spells[0],"learned spell can be equipped to Q");
 const copy=JSON.parse(before);copy.quickSpell=s.quickSpell;check(JSON.stringify(s)===JSON.stringify(copy),"equipping changes only quick slot, no turn, focus or RNG");
 for(const key of ["mend","toString",null,3]){const saved=JSON.stringify(s);r=E.act(s,{type:"equipSpell",spell:key});check(!r.ok&&JSON.stringify(s)===saved,"unknown or unlearned Q choice rejected without mutation");}
 check(E.valid(s),"equipped spell persists as valid save");delete s.quickSpell;check(E.valid(s),"older saves without quick slot remain valid");
 s.quickSpell=null;check(!E.valid(s),"null quick slot is invalid");s.quickSpell="toString";s.spells.push("toString");check(!E.valid(s),"prototype spell names cannot enter saves");
 for(const rules of [1,2,3]){const r=E.create("stunt",404,"standard",rules),saved=JSON.stringify(r);check(!E.act(r,{type:"resupply"}).ok&&JSON.stringify(r)===saved,"no field purchases under any saved rules");}
}
console.log(JSON.stringify({checks,rareFloors:rare,failures:0}));
