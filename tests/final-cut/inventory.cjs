"use strict";
const assert=require("node:assert/strict"),E=require("../../includes/modules/arcade/final-cut/engine.js");let checks=0;
const check=(v,m)=>{assert.ok(v,m);checks++;},copy=s=>JSON.parse(JSON.stringify(s));
const piece=(slot="weapon",effect="echo",power=2)=>({slot,name:"Test spare",rarity:"Studio",effect,power});
const create=()=>{const s=E.create("scream",806);s.enemies=[];return s;};
function act(s,a){const r=E.act(s,a);check(r.ok,JSON.stringify(a)+":"+r.reason);check(E.valid(s),"valid inventory save after action");return r;}
{
 const s=create(),old=copy(s.equip.weapon),item=piece();s.pending={type:"loot",item};const turn=s.turn;
 act(s,{type:"choose",choice:"store"});check(s.inventory.length===1&&s.inventory[0].effect==="echo","loot can be stored intact");check(JSON.stringify(s.equip.weapon)===JSON.stringify(old)&&s.turn===turn,"storing does not equip or spend a turn");
 check(E.stats(s).atk===s.atk,"stored gear has no passive stat effect");
 s.inventory.push(piece("wardrobe","trench",3));s.wardUsed=true;s.openingCast=true;
 act(s,{type:"equipItem",index:0});check(E.stats(s).atk===s.atk+2&&s.inventory[0].name===old.name,"equipping swaps outgoing gear into the same slot");check(s.turn===turn+1&&s.lastAction==="gear"&&s.sceneTurns===1,"swap costs exactly one turn and counts toward scene pace");
 act(s,{type:"equipItem",index:1});check(s.equip.wardrobe.effect==="trench"&&s.wardUsed&&s.openingCast,"swapping cannot refresh once-per-floor gear charges");
 const saved=copy(s);delete saved.inventory;check(E.valid(saved),"older saves without inventory remain valid");
 check(E.valid(copy(s)),"inventory survives a JSON save roundtrip");
}
{
 const s=create(),old=copy(s.equip.weapon);s.pending={type:"loot",item:piece()};act(s,{type:"choose",choice:"equip"});check(s.equip.weapon.effect==="echo"&&s.inventory[0].name===old.name&&s.inventory[0].slot==="weapon","equipping a find keeps previous equipment");
}
{
 const s=create();s.inventory=Array.from({length:12},()=>piece());s.pending={type:"loot",item:piece("charm","rhythm")};
 {const before=JSON.stringify(s);check(!E.act(s,{type:"choose",choice:"store"}).ok&&JSON.stringify(s)===before,"full inventory rejects pickup without losing the find");}
 const turn=s.turn,gold=s.gold;act(s,{type:"dropItem",index:4});check(s.pending?.type==="loot"&&s.inventory.length===11&&s.gold===gold&&s.turn===turn,"pending loot permits leaving a spare on floor to make room");
 act(s,{type:"choose",choice:"store"});check(s.inventory.length===12&&s.inventory[11].effect==="rhythm","new find stores after making room");
 act(s,{type:"equipItem",index:0});check(s.inventory.length===12,"full bag can still swap gear without needing a free slot");
}
{
 const s=create();s.inventory=[piece()];s.enemies=[{id:"threat",kind:"shade",name:"Threat",x:s.player.x+1,y:s.player.y,hp:20,maxHp:20,atk:1,range:1,xp:0,boss:false,alert:true,intent:null,stun:0,phase:0,armor:0,summoned:false}];
 for(const type of ["equipItem","dropItem","sellItem"]){const before=JSON.stringify(s);check(!E.act(s,{type,index:0}).ok&&JSON.stringify(s)===before,"alerted foes prevent inventory combat exploits");}
 s.pending={type:"talent"};check(!E.act(s,{type:"sellItem",index:0}).ok,"talent choices cannot be bypassed with inventory actions");
}
{
 const s=create();s.inventory=[piece()];s.mp=0;s.objects.push({type:"concession",...s.entry,sold:[],item:piece()});s.floor=4;s.equip.charm={name:"Golden Ticket",rarity:"Studio",power:1,effect:"golden"};const turn=s.turn;
 check(E.act(s,{type:"sellItem",index:0}).ok,"sale succeeds at counter");check(s.inventory.length===0&&s.mp===3&&s.gold===14&&s.turn===turn,"sale consumes one spare and applies Golden Ticket once");
 const saved=JSON.stringify(s);check(!E.act(s,{type:"sellItem",index:0}).ok&&JSON.stringify(s)===saved,"sold spare cannot be sold again");
}
{
 for(const inventory of [null,{},Array.from({length:13},()=>piece()),[{...piece(),slot:"wardrobe"}],[{...piece(),effect:"toString"}],[{...piece(),power:-1}],[{...piece(),name:5}]]){const s=create();s.inventory=inventory;check(!E.valid(s),"malformed inventory rejected");}
 const s=create();s.inventory=[piece()];for(const index of [-1,1,0.5,"0",null]){const saved=JSON.stringify(s);check(!E.act(s,{type:"equipItem",index}).ok&&JSON.stringify(s)===saved,"invalid item indices cannot mutate a run");}
 s.ended=true;check(!E.act(s,{type:"equipItem",index:0}).ok,"completed takes allow inventory inspection only");
}
{
 const s=create();s.gold=200;const shop={type:"concession",...s.entry,sold:[],item:piece("charm","rhythm")};s.objects.push(shop);
 s.floor=4;check(E.act(s,{type:"buy",choice:"prop"}).ok,"buy at scheduled counter");check(E.act(s,{type:"choose",choice:"store"}).ok,"store bought gear");s.floor=1;check(E.valid(s),"restored fixture remains valid");check(shop.sold.includes("prop")&&s.inventory[0].effect==="rhythm","bought equipment can be stored and remains sold");
 const bag=JSON.stringify(s.inventory),exit=s.objects.find(o=>o.type==="exit");s.player.x=exit.x;s.player.y=exit.y;act(s,{type:"descend"});act(s,{type:"ascend"});check(JSON.stringify(s.inventory)===bag,"inventory travels across stored floors without duplication or loss");
 const malformed=create();malformed.inventory=Array(2);check(!E.valid(malformed),"sparse inventories cannot bypass item validation");
}
console.log(JSON.stringify({checks,failures:0,fullPlaythroughs:0}));
