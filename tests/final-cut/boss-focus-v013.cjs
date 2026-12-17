"use strict";
// Isolated encounters and terrain audits only. Never descends or simulates a run.
const E=require('../../includes/modules/arcade/final-cut/engine.js'),fs=require('node:fs');
const copy=s=>JSON.parse(JSON.stringify(s)),dirs=[[1,0],[-1,0],[0,1],[0,-1]],at=(a,b)=>a.x===b.x&&a.y===b.y;
function setup(id,floor,seed=1,difficulty='standard'){
 const base=E.create(id,seed,difficulty),s=E.warpForTesting(base,floor,{allowed:true,floor,runId:base.runId},true).run;
 const boss=s.enemies.find(e=>e.boss);s.enemies=[boss];s.objects=s.objects.filter(o=>['exit','upstairs'].includes(o.type));s.seen.fill(1);boss.alert=true;
 const spots=[];for(let y=0;y<s.h;y++)for(let x=0;x<s.w;x++)if(s.grid[y*s.w+x]===1&&E.dist({x,y},boss)===2&&E.line(s,{x,y},boss))spots.push({x,y});
 Object.assign(s.player,spots[seed%spots.length]);return s;
}
function routes(s,steps){const q=[{...s.player,first:null,n:0}],seen=new Set([`${s.player.x},${s.player.y}`]);for(let i=0;i<q.length;i++){const p=q[i];if(p.n===steps)continue;for(const [dx,dy] of dirs){const x=p.x+dx,y=p.y+dy,k=`${x},${y}`;if(seen.has(k)||x<0||y<0||x>=s.w||y>=s.h||s.grid[y*s.w+x]!==1||s.enemies.some(e=>e.hp>0&&e.x===x&&e.y===y))continue;seen.add(k);q.push({x,y,first:p.first||{dx,dy},n:p.n+1});}}return q;}
function safeRoutes(s,steps){const immediate=s.enemies.filter(e=>e.intent&&!e.intent.delay).flatMap(e=>e.intent.tiles),all=s.enemies.flatMap(e=>e.intent?.tiles||[]);return routes(s,steps).filter(p=>!all.some(t=>at(t,p))&&(!p.first||!immediate.some(t=>t.x===s.player.x+p.first.dx&&t.y===s.player.y+p.first.dy)));}
function policyRaw(s,style='tactical'){
 const boss=s.enemies.find(e=>e.boss),near=s.enemies.slice().sort((a,b)=>E.dist(a,s.player)-E.dist(b,s.player)),e=near[0],d=E.dist(e,s.player),cast=(key,range)=>s.mp>=E.castCost(s,key==='skill'?'skill':'spell',key)&&d<=range&&E.line(s,s.player,e);
 if(style==='tactical'){
  const threats=s.enemies.filter(e=>e.intent?.tiles.some(t=>at(t,s.player)));
  if(threats.length){
   if(['scream','director'].includes(s.classId)&&d===1&&cast('skill',4)&&!e.stun&&!e.stunWard)return {type:'skill',target:e.id};
   const steps=threats.some(e=>!e.intent.delay)?1:2,escape=safeRoutes(s,steps).filter(p=>p.first).sort((a,b)=>a.n-b.n||E.dist(a,boss)-E.dist(b,boss))[0];
   if(escape)return {type:'move',...escape.first};
   if(s.potions&&s.hp<s.maxHp*.45)return {type:'potion'};return {type:'wait'};
  }
  if(s.hp<s.maxHp*.45&&s.potions)return {type:'potion'};
 }
 if(['scream','director'].includes(s.classId)&&d===1&&!e.stun&&(style==='mash'||!e.stunWard)&&cast('skill',4))return {type:'skill',target:e.id};
 if(s.classId==='stunt'&&d===1&&!s.primed&&cast('skill',1))return {type:'skill',target:e.id};
 if(['noir','illusion'].includes(s.classId)&&cast('skill',s.classId==='noir'?7:6))return {type:'skill',target:e.id};
 if(d===1)return {type:'move',dx:e.x-s.player.x,dy:e.y-s.player.y};
 const paths=routes(s,10).filter(p=>p.first&&E.dist(p,e)===1).sort((a,b)=>a.n-b.n),path=paths[0];
 return path?{type:'move',...path.first}:{type:'wait'};
}
function policy(s,style='tactical'){
 const a=policyRaw(s,style);if(style!=='tactical'||a.type!=='move')return a;
 const destination={x:s.player.x+a.dx,y:s.player.y+a.dy};if(s.enemies.some(e=>at(e,destination)))return a;
 if(!s.enemies.some(e=>e.intent?.tiles.some(t=>at(t,destination))))return a;
 const boss=s.enemies.find(e=>e.boss),alternatives=safeRoutes(s,1).filter(p=>p.first).sort((a,b)=>E.dist(a,boss)-E.dist(b,boss));
 return alternatives[0]?{type:'move',...alternatives[0].first}:{type:'wait'};
}
function fight(id,floor,seed,difficulty,style){
 const s=setup(id,floor,seed,difficulty),startHp=s.hp,actions=[],patterns=new Set();let cast=0,followups=0,fired=0,damage=0;
 for(let n=0;n<120&&!s.ended&&s.enemies.some(e=>e.boss);n++){
  if(s.pending){E.act(s,{type:'choose',choice:s.pending.type==='talent'?'vitality':'leave'});continue;}
  const boss=s.enemies.find(e=>e.boss);if(boss.intent&&!['RECOVERING'].includes(boss.intent.label))patterns.add(boss.intent.label);
  const a=policy(s,style),before=s.hp,wasStunned=boss.stun>0,r=E.act(s,a);if(!r.ok)throw Error(r.reason);actions.push(a);damage+=Math.max(0,before-s.hp);cast+=a.type==='skill';followups+=wasStunned&&a.type==='move'&&Math.abs(a.dx)+Math.abs(a.dy)===1&&E.dist(s.player,boss)===1;fired+=r.effects.filter(e=>e.key.startsWith('enemy-')&&!['UNDERSTUDY'].includes(e.label)).length;
 }
 return {id,floor,seed,difficulty,style,won:!s.enemies.some(e=>e.boss),dead:s.ended,turns:s.turn,hp:s.hp,maxHp:s.maxHp,startHp,damage,cast,followups,fired,patterns:[...patterns],actions};
}
function audit(){let tested=0,boxed=0;const examples=[];
 for(const floor of [5,10,15])for(let seed=1;seed<=12;seed++){
  const base=setup('scream',floor,seed),boss=base.enemies[0];
  for(let y=boss.y-4;y<=boss.y+4;y++)for(let x=boss.x-4;x<=boss.x+4;x++){
   if(x<0||y<0||x>=base.w||y>=base.h||base.grid[y*base.w+x]!==1||at({x,y},boss)||E.dist({x,y},boss)>7||!E.line(base,{x,y},boss))continue;
   for(let phase=0;phase<3;phase++){const s=copy(base);Object.assign(s.player,{x,y});s.enemies[0].phase=phase;E.act(s,{type:'wait'});if(!s.enemies[0].intent?.tiles.some(p=>at(p,s.player)))continue;tested++;if(!safeRoutes(s,2).length){boxed++;if(examples.length<12)examples.push({floor,seed,x,y,phase,label:s.enemies[0].intent.label});}}
  }
 }
 return {tested,boxed,examples};
}
if(require.main===module){const results=[];for(const difficulty of ['matinee','standard','premiere'])for(const c of E.CLASSES)for(const floor of [5,10,15])results.push(fight(c.id,floor,1,difficulty,'tactical'));for(const c of E.CLASSES)for(const floor of [5,10,15])results.push(fight(c.id,floor,1,'standard','mash'));
 const terrain=audit(),report={fullPlaythroughs:0,encounters:results.length,terrain,results};fs.writeFileSync(process.argv[2]||'output/final-cut/v013-before.json',JSON.stringify(report,null,2));console.log(JSON.stringify({encounters:results.length,terrain,groups:E.CLASSES.map(c=>({id:c.id,tactical:results.filter(r=>r.id===c.id&&r.style==='tactical').map(({floor,difficulty,won,hp,damage,turns,fired,patterns})=>({floor,difficulty,won,hp,damage,turns,fired,patterns:patterns.length})),mash:results.filter(r=>r.id===c.id&&r.style==='mash').map(({floor,won,hp,damage,turns})=>({floor,won,hp,damage,turns}))}))}));}
module.exports={setup,routes,safeRoutes,policy,fight,audit};
