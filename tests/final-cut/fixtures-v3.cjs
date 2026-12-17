// Review-only setup states, imported through the normal save UI; not completion evidence.
const fs=require("node:fs"),E=require("../../includes/modules/arcade/final-cut/engine.js");
function write(name,s){if(!E.valid(s))throw Error(name+" invalid");fs.writeFileSync("output/final-cut/qa-v3-"+name+".json",JSON.stringify({version:1,run:s,meta:{runs:0,bestFloor:s.floor,victories:0,stars:0,recorded:[]},settings:{sound:false,music:false}}));}
const shop=E.create("noir",33);shop.floor=14;E.generate(shop);const stand=shop.objects.find(o=>o.type==="concession");shop.player={x:stand.x,y:stand.y,shield:0};shop.enemies=[];shop.gold=250;shop.hp=20;shop.mp=0;write("concession",shop);
for(const kind of ["projector","slasher"]){
 let found=false;
 for(let seed=1;seed<500&&!found;seed++){
  const s=E.create("noir",seed);s.floor=14;E.generate(s);const e=s.enemies.find(e=>e.elite===kind);if(!e)continue;
  for(const [dx,dy]of[[3,0],[-3,0],[0,3],[0,-3]]){
   const p={x:e.x+dx,y:e.y+dy};if(!E.walkable(s,p.x,p.y)||!E.line(s,p,e))continue;
   s.player={...p,shield:0};s.enemies=[e];s.objects=[];e.alert=true;E.act(s,{type:"wait"});
   if(!e.intent)continue;write(kind,s);found=true;break;
  }
 }
 if(!found)throw Error("No review fixture for "+kind);
}
console.log("3 valid review fixtures written");
