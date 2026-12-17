"use strict";
const E=require('../../includes/modules/arcade/final-cut/engine.js'),fs=require('node:fs'),assert=require('node:assert/strict');
let checks=0;const cases=[],check=(v,m)=>{assert.ok(v,m);checks++;},clone=s=>JSON.parse(JSON.stringify(s));
const piece={slot:'weapon',name:'Spare prop',power:2,rarity:'Studio',effect:'echo'};
function arena(floor=5,phase=0,classId='noir'){
 const p=JSON.parse(fs.readFileSync(`output/final-cut/qa-v08-boss-${floor}.json`));const s=p.run;s.classId=classId;s.xp=0;s.grid.fill(1);s.seen.fill(1);s.objects=s.objects.filter(o=>['exit','upstairs'].includes(o.type));s.hp=s.maxHp=1000;s.mp=s.maxMp=100;s.enemies[0]=Object.assign(s.enemies[0],{x:14,y:10,phase,hp:1000,maxHp:1000,atk:12,intent:null,stun:0});s.player.x=10;s.player.y=10;return s;
}
{
 const s=arena();s.enemies=[];s.inventory=Array.from({length:12},()=>clone(piece));s.pending={type:'loot',item:clone(piece)};const old=clone(s.equip.weapon),turn=s.turn;
 check(E.act(s,{type:'choose',choice:'equip'}).ok&&!s.pending,'full bag can equip a find');check(s.inventory.length===12&&s.equip.weapon.effect==='echo','full bag retained and new item equipped');check(s.objects.some(o=>o.type==='equipment'&&o.item.name===old.name),'previous gear remains on ground');check(s.turn===turn&&E.valid(s),'choice is free and save valid');
 s.pending={type:'loot',item:clone(piece)};check(E.act(s,{type:'choose',choice:'leave'}).ok&&!s.pending,'full bag can leave a find');check(E.act(s,{type:'move',dx:1,dy:0}).ok,'movement resumes after leaving');
 const crowded=arena();crowded.enemies=[];crowded.inventory=clone(s.inventory);crowded.pending={type:'loot',item:clone(piece)};crowded.objects=Array.from({length:100},()=>({type:'gold',x:20,y:20}));const before=JSON.stringify(crowded);check(!E.act(crowded,{type:'choose',choice:'equip'}).ok&&JSON.stringify(crowded)===before,'object cap never destroys gear');
}
for(const classId of E.CLASSES.map(c=>c.id))for(const floor of [5,10,15])for(let phase=0;phase<3;phase++){
 const s=arena(floor,phase,classId),boss=s.enemies[0],hp=s.hp;
 E.act(s,{type:'wait'});check(boss.intent?.delay===1&&boss.intent.tiles.length<=25,'boss attack has bounded two-turn warning');check(s.hp===hp,'windup does not hit');
 check(E.valid(clone(s)),'all boss windups survive save roundtrip');
 if(classId==='noir')cases.push(clone(s));
 const tiles=boss.intent.tiles;let route;
 const dirs=[[0,1],[0,-1],[1,0],[-1,0],[0,0]];
 for(const a of dirs)for(const b of dirs){const p={x:10+a[0]+b[0],y:10+a[1]+b[1]};if(!tiles.some(t=>t.x===p.x&&t.y===p.y)&&!s.enemies.some(e=>e.x===p.x&&e.y===p.y))route||=[a,b];}
 check(!!route,'each class can escape each pattern within its warning');
 for(const [dx,dy] of route)E.act(s,dx||dy?{type:'move',dx,dy}:{type:'wait'});
 check(s.hp===hp,'correct positioning avoids all boss damage');check(boss.intent?.label==='RECOVERING'||boss.intent?.label==='TOXIC GROUND · 2','attack gives recovery or lingering hazard');check(E.valid(clone(s)),'resolved attack state saves correctly');
 if(classId==='noir')cases.push(clone(s));
}
for(const floor of [5,10,15])for(let phase=0;phase<3;phase++){
 const s=arena(floor,phase),boss=s.enemies[0];E.act(s,{type:'wait'});const tile=boss.intent.tiles.find(t=>!s.enemies.some(e=>e.x===t.x&&e.y===t.y));Object.assign(s.player,tile);E.act(s,{type:'wait'});const hp=s.hp;const r=E.act(s,{type:'wait'});check(s.hp<hp,'standing in each marked boss pattern deals damage');check(r.effects.some(e=>e.key.startsWith('enemy-')&&e.label!=='UNDERSTUDY'),'each boss pattern fires its own visible effect');
}
{
 const s=arena(10,1),boss=s.enemies[0];for(let i=0;i<3;i++)E.act(s,{type:'wait'});check(boss.intent.label==='TOXIC GROUND · 2','toxic splash leaves two paid turns of ground');const hp=s.hp;E.act(s,{type:'wait'});check(s.hp<hp&&boss.intent.label==='TOXIC GROUND · 1','standing in poison hurts and decrements lifetime');E.act(s,{type:'wait'});check(boss.intent.label==='RECOVERING','poison expires into recovery');const hp2=s.hp;E.act(s,{type:'wait'});check(!boss.intent&&s.hp===hp2,'recovery is safe');
}
{
 const s=arena(5),boss=s.enemies[0];E.act(s,{type:'wait'});boss.stun=1;const hp=s.hp;E.act(s,{type:'wait'});check(!boss.intent&&s.hp===hp,'stun cancels a boss windup');
}
for(const floor of [5,10,15]){
 const p=JSON.parse(fs.readFileSync(`output/final-cut/qa-v08-boss-${floor}.json`));p.run=arena(floor,1);p.run.hp=p.run.maxHp=150;p.run.enemies[0].hp=p.run.enemies[0].maxHp=150;fs.writeFileSync(`output/final-cut/qa-v012-boss-${floor}.json`,JSON.stringify(p));
}
const p=JSON.parse(fs.readFileSync('output/final-cut/qa-v08-boss-5.json'));p.run.enemies=[];p.run.inventory=Array.from({length:12},()=>clone(piece));p.run.pending={type:'loot',item:clone(piece)};fs.writeFileSync('output/final-cut/qa-v012-full-loot.json',JSON.stringify(p));
fs.writeFileSync('output/final-cut/v012-save-cases.json',JSON.stringify(cases.map(run=>({...clone(p),run}))));
console.log(JSON.stringify({checks,failures:0,fullPlaythroughs:0}));
