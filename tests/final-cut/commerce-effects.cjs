"use strict";
const assert=require("node:assert/strict"),fs=require("node:fs"),vm=require("node:vm"),crypto=require("node:crypto"),E=require("../../includes/modules/arcade/final-cut/engine.js");
let checks=0;const check=(v,m)=>{assert.ok(v,m);checks++;},clone=s=>JSON.parse(JSON.stringify(s));
const piece={name:"Echo Microphone",slot:"weapon",effect:"echo",rarity:"Studio",power:2};
function arena(classId="scream") {const s=E.create(classId,870);s.enemies=[];s.objects=s.objects.filter(o=>["exit","upstairs"].includes(o.type));for(let y=7;y<18;y++)for(let x=7;x<21;x++)s.grid[y*s.w+x]=1;s.player.x=10;s.player.y=10;return s;}
function foe(s,kind="shade",x=11,y=10){const e={id:"test",name:"Test enemy",kind,hp:250,maxHp:250,atk:2,range:1,xp:0,boss:false,alert:true,intent:null,stun:0,phase:0,armor:0};s.enemies.push({...e,x,y});return s.enemies.at(-1);}
{
 const s=arena();s.inventory=[clone(piece)];s.pending={type:"loot",item:clone(piece)};
 for(const a of [{type:"salvageItem",index:0},{type:"choose",choice:"salvage"},{type:"sellItem",index:0}]){const before=JSON.stringify(s);check(!E.act(s,a).ok&&JSON.stringify(s)===before,"no remote gold or pending-choice bypass");}
 const initialGold=s.gold;check(E.act(s,{type:"choose",choice:"leave"}).ok&&!s.pending&&s.gold===initialGold,"leave pending gear without gold");
 check(s.objects.some(o=>o.type==="equipment"&&o.item.effect==="echo"),"find retained on floor");
 E.act(s,{type:"wait"});check(!s.pending,"leaving does not reopen loot every turn");
 check(E.act(s,{type:"pickup"}).ok&&s.pending.item.effect==="echo","E retrieves same item without reroll");
 check(E.act(s,{type:"choose",choice:"store"}).ok&&s.inventory.length===2,"retrieved item stows normally");
 const gold=s.gold;check(E.act(s,{type:"dropItem",index:0}).ok&&s.gold===gold&&s.inventory.length===1,"spare drop frees space without money");
 const saved=clone(s);check(E.valid(saved),"ground gear survives save validation");
 saved.objects.find(o=>o.type==="equipment").item.slot="charm";check(!E.valid(saved),"ground slot/effect mismatch rejected");
}
{
 const s=arena();s.floor=4;s.inventory=[clone(piece)];s.mp=0;s.equip.charm={name:"Golden Ticket",effect:"golden",rarity:"Studio",power:1};
 s.objects.push({type:"concession",x:10,y:10,sold:[],item:clone(piece)});
 const turn=s.turn,gold=s.gold;check(E.act(s,{type:"sellItem",index:0}).ok&&s.gold===gold+14&&s.mp===3&&s.inventory.length===0&&s.turn===turn,"counter sale consumes item once and triggers Golden Ticket");
 const before=JSON.stringify(s);check(!E.act(s,{type:"sellItem",index:0}).ok&&JSON.stringify(s)===before,"cannot sell the same spare twice");
 s.inventory=[clone(piece)];s.floor=1;check(!E.act(s,{type:"sellItem",index:0}).ok,"old floor-one shop cannot sell");
 s.gold=200;check(!E.act(s,{type:"buy",choice:"tonic"}).ok,"old floor-one shop cannot buy");
 s.floor=4;foe(s);check(!E.act(s,{type:"sellItem",index:0}).ok,"nearby alerted enemies block selling");
}
// Generate individual floors directly; never traverse or complete a run.
{
 const s=E.create("scream",870);s.enemies=[];s.inventory=[clone(piece)];const entry={...s.entry};
 check(E.act(s,{type:"dropItem",index:0}).ok,"drop equipment in persistent room");
 const exit=s.objects.find(o=>o.type==="exit");s.player.x=exit.x;s.player.y=exit.y;E.act(s,{type:"descend"});s.enemies=[];E.act(s,{type:"ascend"});
 check(E.valid(s)&&s.floor===1&&s.objects.some(o=>o.type==="equipment"&&o.item.effect==="echo"),"ground equipment persists across return stairs");
 s.player.x=entry.x;s.player.y=entry.y;check(E.act(s,{type:"pickup"}).ok&&s.pending.item.effect==="echo","retrieve retained gear after backtracking");
}
for(let seed=1;seed<=12;seed++)for(let floor=1;floor<=15;floor++){
 const s=E.create("scream",seed);s.floor=floor;E.generate(s);
 check(s.objects.filter(o=>o.type==="concession").length===(E.shopFloor(floor)?1:0),"exact shop schedule");
 check(s.enemies.filter(e=>e.boss).length===(floor%5===0?1:0),"boss schedule preserved");
}
for(const c of E.CLASSES){const s=arena(c.id),e=foe(s);const r=E.act(s,{type:"skill",target:e.id});check(r.ok&&r.effects.some(f=>f.key===c.id&&f.label===c.skill),"distinct successful class effect");check(!JSON.stringify(s).includes('"effects"'),"effects never enter save data");}
for(const key of Object.keys(E.SPELLS)){const s=arena(),e=foe(s);s.spells=Object.keys(E.SPELLS);s.hp-=10;const r=E.act(s,{type:"spell",spell:key,target:e.id});check(r.ok&&r.effects.some(f=>f.key===key),"distinct learned spell effect");s.mp=0;check(E.act(s,{type:"spell",spell:key,target:e.id}).effects.length===0,"failed spell has no animation");}
for(const key of ["paparazzi","shade","rat","ghoul","slime","sentinel","boss","projector","slasher","censor","horror","executive"]){
 const s=arena(),e=foe(s);e.kind=key==="boss"?"boss":E.ENEMIES?.[key]?key:"shade";if(["projector","slasher"].includes(key))e.elite=key;
 e.intent={tiles:[{x:10,y:10}],label:({censor:"CENSOR’S CROSS",horror:"MONSTER SMASH",executive:"HOSTILE TAKEOVER"}[key]||"STRIKE")};
 if(!["projector","slasher","censor","horror","executive"].includes(key))e.kind=key;
 const r=E.act(s,{type:"wait"});check(r.effects.some(f=>f.key==="enemy-"+key),"actual enemy resolution emits correct effect");
}
{
 const s=arena(),e=foe(s);e.intent={tiles:[{x:10,y:10}],label:"STRIKE",delay:1};
 check(!E.act(s,{type:"wait"}).effects.length,"windup countdown does not emit a fired attack");
 e.stun=1;check(!E.act(s,{type:"wait"}).effects.length,"stunned enemy does not animate canceled attack");
}
const context={window:{}};vm.runInNewContext(fs.readFileSync("includes/modules/arcade/final-cut/art.js","utf8"),context);const A=context.window.FinalCutArt,signatures=[];
for(const key of A.effectKeys){
 const commands=[],ctx=new Proxy({canvas:{width:320,height:180}},{get:(t,k)=>k in t?t[k]:(...args)=>commands.push([k,...args]),set:(t,k,v)=>{t[k]=v;return true;}});
 const event={key,from:{x:2,y:3},to:{x:6,y:3},tiles:[{x:5,y:3},{x:6,y:3},{x:7,y:3}],label:"ABILITY"};
 A.effect(ctx,event,{x:0,y:0},0.4);check(commands.length>8,"effect draws visible geometry");signatures.push(crypto.createHash("sha256").update(JSON.stringify(commands)).digest("hex"));
 A.effect(ctx,event,{x:0,y:0},0.4,true);check(commands.every(c=>c.slice(1).every(v=>typeof v!=="number"||Number.isFinite(v))),"normal and reduced-motion geometry finite");
}
check(new Set(signatures).size===A.effectKeys.length,"every hero and monster effect has distinct geometry");
console.log(JSON.stringify({checks,failures:0,effects:A.effectKeys.length,fullPlaythroughs:0}));
