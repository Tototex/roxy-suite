"use strict";
const assert=require("node:assert/strict"),fs=require("node:fs"),E=require("../../includes/modules/arcade/final-cut/engine.js");
let checks=0;const check=(v,m)=>{assert.ok(v,m);checks++;},copy=s=>JSON.parse(JSON.stringify(s));
function arena(rules=4){const s=E.create("noir",880,"standard",rules);s.grid.fill(1);s.seen.fill(1);s.player.x=10;s.player.y=10;s.enemies=[];s.objects=s.objects.filter(o=>["exit","upstairs"].includes(o.type));return s;}
function foe(s,extra={}){const e={id:"tempo-qa",x:14,y:10,kind:"shade",name:"Test foe",hp:100,maxHp:100,atk:10,range:1,xp:0,boss:false,alert:true,stun:0,phase:0,intent:null,armor:0,summoned:false,...extra};s.enemies.push(e);return e;}
{
 const s=arena(),e=foe(s,{tempo:"runner"});E.act(s,{type:"wait"});check(e.x===12&&e.y===10,"runner takes exactly two legal steps");
 const approachHp=s.hp;const approach=E.act(s,{type:"wait"});check(e.x===11&&!e.intent&&s.hp<approachHp,"runner spends its spare action striking after one step");
 check(approach.effects.some(f=>f.label==="QUICK STRIKE"),"closing strike has a visible attack effect");
 E.act(s,{type:"wait"});check(e.intent?.tiles.some(p=>p.x===10&&p.y===10),"runner telegraphs before striking");
 const hp=s.hp;E.act(s,{type:"move",dx:0,dy:1});check(s.hp===hp,"runner strike can be sidestepped");
 const blocked=arena(),r=foe(blocked,{tempo:"runner"});foe(blocked,{id:"blocker",x:13,y:10,alert:false,stun:10});E.act(blocked,{type:"wait"});check(r.x===14,"runner cannot phase through another monster");
 const stunned=arena(),z=foe(stunned,{tempo:"runner",stun:1});E.act(stunned,{type:"wait"});check(z.x===14,"stun cancels the runner's entire turn");
 const two=arena(),t=foe(two,{tempo:"runner",x:13});const twoHp=two.hp;E.act(two,{type:"wait"});check(t.x===11&&two.hp===twoHp,"two steps leave no action for an attack even when adjacent");
 const guard=arena();foe(guard,{tempo:"runner",x:12});const guardHp=guard.hp;E.act(guard,{type:"wait"});const guardLoss=guardHp-guard.hp;
 const exposed=arena();foe(exposed,{tempo:"runner",x:11});const exposedHp=exposed.hp;E.act(exposed,{type:"move",dx:-1,dy:0});check(exposedHp-exposed.hp>guardLoss,"guard mitigates the closing strike");
}
{
 const s=arena(),e=foe(s,{tempo:"duelist",x:11,intent:{label:"DOUBLE STRIKE · 2 HITS",tiles:[{x:10,y:10}]}});E.act(s,{type:"wait"});
 check(s.log.filter(l=>/Test foe \([12]\/2\): you take/.test(l.text)).length===2,"duelist resolves exactly two weaker blows");
 const dodge=arena();foe(dodge,{tempo:"duelist",x:11,intent:{label:"DOUBLE STRIKE · 2 HITS",tiles:[{x:10,y:10}]}});const hp=dodge.hp;E.act(dodge,{type:"move",dx:0,dy:1});check(dodge.hp===hp,"one sidestep avoids both blows");
 const lethal=arena();lethal.hp=1;foe(lethal,{tempo:"duelist",x:11,intent:{label:"DOUBLE STRIKE · 2 HITS",tiles:[{x:10,y:10}]}});E.act(lethal,{type:"wait"});check(lethal.ended&&lethal.log.filter(l=>/ended this take/.test(l.text)).length===1,"first lethal blow ends run once without a second death");
}
for(const floor of [5,10,15]){
 const s=arena();s.floor=floor;const e=foe(s,{x:11,kind:"boss",boss:true,hp:1,maxHp:1});
 const r=E.act(s,{type:"skill",target:e.id}),key={5:"death-censor",10:"death-horror",15:"death-executive"}[floor];
 check(r.effects.filter(f=>f.key===key).length===1,"boss emits unique death effect once");check(!s.enemies.includes(e)&&s.bosses===1,"boss removed and rewarded in same action");
 check(r.effects.find(f=>f.key===key).sprite==={5:"censor",10:"horror",15:"boss"}[floor],"death retains correct original sprite");
 const after=E.act(s,{type:"wait"});check(!after.effects.some(f=>f.key.startsWith("death-")),"death effect never replays from state");
}
for(const kind of ["paparazzi","ghoul"]){
 const s=arena();s.floor=3;const e=foe(s,{kind,tempo:"duelist",x:12});E.act(s,{type:"wait"});check(e.x===11&&!e.intent,"speed variant does not inherit the source monster's ranged reach");E.act(s,{type:"wait"});check(e.intent.tiles.length===1,"speed variant marks only its one melee target tile");
}
{
 const s=arena();foe(s,{kind:"slime",tempo:"duelist",x:11,intent:{label:"DOUBLE STRIKE · 2 HITS",tiles:[{x:10,y:10}]}});E.act(s,{type:"wait"});check(s.exposed===0,"speed variant does not inherit ooze armor exposure");
}
{
 const s=arena(),e=foe(s,{x:11,hp:1,maxHp:1,tempo:"runner"});const r=E.act(s,{type:"skill",target:e.id});check(r.effects.some(f=>f.key==="death-mob"&&f.sprite==="runner"),"ordinary kill retains corpse sprite for squash/fade");check(!JSON.stringify(s).includes('"death-mob"'),"death effects are never persisted");
}
for(const rules of [1,2,3,4])for(const won of [false,true]){
 const s=arena(rules);s.ended=true;s.won=won;s.kills=3;s.bosses=won?3:0;s.floor=won?15:1;if(rules>=3)s.sceneResults=[];
 const record=E.scoreRecord(s);check(record&&record.score===E.score(s)&&record.won===won,"both death and victory score under every rules generation");
 check(record.cleared===(rules>=3?0:won?15:0),"classic scenes count without inventing pace data");
}
{
 const s=arena();check(E.scoreRecord(s)===null,"unfinished take does not record prematurely");s.ended=true;s.kills=0;s.bosses=0;check(E.scoreRecord(s).score===0,"zero-score deaths still produce a result");
}
for(let seed=1;seed<=25;seed++)for(const floor of [3,8]){
 const s=E.create("noir",seed);s.floor=floor;E.generate(s);const tempo=s.enemies.filter(e=>e.tempo);
 check(tempo.length===1&&tempo[0].tempo===(floor===3?"runner":"duelist"),"intro floors always introduce exactly one fast monster");check(!tempo[0].boss&&!tempo[0].elite&&tempo[0].range===1,"speed enemies never stack rare or boss abilities");
}
{
 const s=arena();foe(s,{tempo:"runner"});check(E.valid(s),"speed enemy accepted in saves");
 for(const extra of [{tempo:"teleporter"},{tempo:"runner",range:3},{tempo:"runner",boss:true},{tempo:"runner",elite:"slasher",cooldown:0}]){const b=copy(s);Object.assign(b.enemies[0],extra);check(!E.valid(b),"malformed speed enemy rejected");}
}
// Small browser fixtures, never complete or simulate a run.
function profile(run){return {version:1,run,meta:{runs:0,bestFloor:0,victories:0,stars:0,recorded:[]},settings:{music:false,sound:false}};}
if(process.argv.includes("--fixtures")){
 const out="output/final-cut/",move=arena();foe(move,{x:8,y:10,stun:50});fs.writeFileSync(out+"qa-v08-hold.json",JSON.stringify(profile(move)));
 const death=arena(1);death.hp=1;foe(death,{x:11,intent:{label:"STRIKE",tiles:[{x:10,y:10}]},atk:99});fs.writeFileSync(out+"qa-v08-death.json",JSON.stringify(profile(death)));
 const shop=JSON.parse(fs.readFileSync(out+"qa-v07-shop.json","utf8"));foe(shop.run,{x:shop.run.player.x+1,y:shop.run.player.y,atk:1});shop.run.grid[shop.run.player.y*35+shop.run.player.x+1]=1;fs.writeFileSync(out+"qa-v08-unsafe-shop.json",JSON.stringify(shop));
 const winner=JSON.parse(fs.readFileSync(out+"v4-browser-winner.json","utf8"));winner.meta=profile(null).meta;fs.writeFileSync(out+"qa-v08-victory.json",JSON.stringify(winner));
 for(const floor of [5,10,15]){
  const s=arena();s.floor=floor;s.deepest=floor;s.floors=[];s.sceneResults=[];s.entry={x:10,y:10};s.objects=[{type:"upstairs",...s.entry},{type:"exit",x:20,y:10}];
  for(let f=1;f<floor;f++){const old=E.create("noir",880);old.floor=f;E.generate(old);old.enemies=[];s.floors.push(Object.fromEntries(["floor","grid","seen","rooms","enemies","objects","entry","sceneTurns","sceneKills","wardUsed","openingCast"].map(k=>[k,old[k]])));s.sceneResults.push({floor:f,turns:0,kills:0,boss:f%5===0});}
  s.xp=21;foe(s,{x:11,kind:"boss",name:E.BIOMES[Math.floor((floor-1)/5)].boss,boss:true,hp:1,maxHp:1,xp:1});check(E.valid(s),"boss death browser fixture valid");fs.writeFileSync(out+`qa-v08-boss-${floor}.json`,JSON.stringify(profile(s)));
 }
 for(const file of ["qa-v08-hold.json","qa-v08-death.json","qa-v08-unsafe-shop.json","qa-v08-victory.json"]){const p=JSON.parse(fs.readFileSync(out+file));check(E.valid(p.run),"browser fixture valid "+file);}
}
console.log(JSON.stringify({checks,failures:0,fullPlaythroughs:0}));
