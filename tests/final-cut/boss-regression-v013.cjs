"use strict";
const E=require('../../includes/modules/arcade/final-cut/engine.js'),{setup,audit}=require('./boss-focus-v013.cjs'),assert=require('node:assert/strict'),fs=require('node:fs');
let checks=0;const check=(v,m)=>{assert.ok(v,m);checks++;},copy=s=>JSON.parse(JSON.stringify(s)),cases=[];
for(const floor of [5,10,15])for(const id of ['scream','director']){
 const s=setup(id,floor),boss=s.enemies[0];boss.hp=boss.maxHp=1000;s.hp=s.maxHp=1000;s.mp=s.maxMp=100;
 const spot=[[1,0],[-1,0],[0,1],[0,-1]].map(([dx,dy])=>({x:boss.x+dx,y:boss.y+dy})).find(p=>s.grid[p.y*s.w+p.x]===1);Object.assign(s.player,spot);
 E.act(s,{type:'wait'});const phase=boss.phase;E.act(s,{type:'skill',target:boss.id});check(boss.stun===1&&boss.stunWard===true&&!boss.intent,'first interrupt leaves a real follow-up');check(boss.phase===phase+1,'interrupted pattern advances rather than repeats');
 const mp=s.mp,hp=boss.hp;E.act(s,{type:'move',dx:boss.x-s.player.x,dy:boss.y-s.player.y});check(boss.hp<hp&&boss.stun===0,'one stunned melee follow-up works');if(id==='scream')check(s.mp>mp,'Scream Queen focus synergy remains');
 cases.push(copy(s));const hp2=boss.hp;E.act(s,{type:'skill',target:boss.id});check(boss.stun===0&&boss.stunWard&&!!boss.intent,'repeat cast cannot stunlock boss');if(id==='scream')check(boss.hp<hp2,'resisted stun still deals spell damage');check(E.valid(copy(s)),'ward state survives serialization');
 for(let n=0;n<3&&boss.stunWard;n++)E.act(s,{type:'wait'});check(!boss.stunWard,'resistance expires when an attack fires, including a miss');E.act(s,{type:'skill',target:boss.id});check(boss.stun===1&&boss.stunWard,'next interrupt becomes available');
 const invalid=copy(s);invalid.enemies[0].stunWard='yes';check(!E.valid(invalid),'ward marker requires boolean');invalid.enemies[0].stunWard=true;invalid.enemies[0].boss=false;check(!E.valid(invalid),'ordinary monsters cannot gain boss ward');
}
const terrain=audit();check(terrain.tested===2053&&terrain.boxed===0,'all audited warning shapes preserve a two-step terrain escape');
const p=JSON.parse(fs.readFileSync('output/final-cut/qa-v08-boss-5.json'));fs.writeFileSync('output/final-cut/v013-save-cases.json',JSON.stringify(cases.map(run=>({...copy(p),run}))));
for(const floor of [5,10,15]){const run=setup('scream',floor,2);run.hp=Math.floor(run.maxHp*.8);run.mp=Math.floor(run.maxMp*.7);run.potions=1;const boss=run.enemies[0];for(const p of [[1,0],[-1,0],[0,1],[0,-1]].map(([dx,dy])=>({x:boss.x+dx,y:boss.y+dy})))if(run.grid[p.y*run.w+p.x]===1){Object.assign(run.player,p);break;}fs.writeFileSync(`output/final-cut/qa-v013-scream-${floor}.json`,JSON.stringify({...copy(p),run}));}
console.log(JSON.stringify({checks,terrain,fullPlaythroughs:0}));
