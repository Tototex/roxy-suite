const assert=require('node:assert/strict'),fs=require('node:fs'),E=require('../../includes/modules/arcade/final-cut/engine.js'),I=require('../../includes/modules/arcade/final-cut/input.js');let checks=0;
const check=(v,m)=>{assert.ok(v,m);checks++;};
{
 const s=E.create('noir',1001);s.enemies=[];s.hp-=10;s.mp-=10;
 const hp=s.hp,mp=s.mp;for(let i=0;i<8;i++)E.act(s,{type:'wait'});
 check(s.hp===hp+1&&s.mp===mp+1,'bounded health and focus recover on paid turns');
 const before=JSON.stringify(s);E.act(s,{type:'equipSpell',spell:'skill'});check(s.hp===hp+1&&s.mp===mp+1&&s.turn===8,'free selection cannot farm recovery');
 s.hp=s.maxHp;s.mp=s.maxMp;for(let i=0;i<8;i++)E.act(s,{type:'wait'});check(s.hp<=s.maxHp&&s.mp<=s.maxMp,'recovery never exceeds maxima');
}
{
 const s=E.create('noir',1001);s.enemies=[];s.reinforcements=[{floor:1,turns:9,next:10,serial:0}];const r=E.act(s,{type:'wait'});
 check(s.enemies.some(e=>e.reinforcement),'reinforcements still spawn');check(!r.effects.some(e=>e.key==='reinforcement')&&!s.log.some(l=>/Footsteps from the wings/.test(l.text)),'spawn is silent without visual or log warning');
}
{
 const base=E.create('noir',1001),s=E.warpForTesting(base,4,{allowed:true,floor:4,runId:base.runId}).run;s.enemies=[];const shop=s.objects.find(o=>o.type==='concession');Object.assign(s.player,{x:shop.x,y:shop.y});s.gold=2000;
 shop.sold=['tonic','soda','meal'];
 for(const id of ['tonic','soda','meal'])for(let n=0;n<2;n++){s.hp=1;s.mp=0;check(E.act(s,{type:'buy',choice:id}).ok,'supplies repeat even on a previously sold-out saved stand');}
 check(E.act(s,{type:'buy',choice:'prop'}).ok,'equipment available once');E.act(s,{type:'choose',choice:'store'});check(!E.act(s,{type:'buy',choice:'prop'}).ok,'equipment alone sells out');check(E.valid(s),'repeat purchases remain save-compatible');
 const gold=s.gold;check(E.act(s,{type:'sellItem',index:0}).ok&&s.gold>gold&&s.inventory.length===0,'single sell action consumes item immediately');
}
{
 let cb,moves=0,control;control=I.create(()=>{moves++;control.stop();return true;},()=>true,{setTimeout(fn){cb=fn;return 1;},clearTimeout(){}});control.down('right');check(moves===1&&!cb,'sighting interruption inside movement does not schedule more travel');
}
const p=JSON.parse(fs.readFileSync('output/final-cut/qa-v08-hold.json','utf8'));p.run.enemies[0].x=18;p.run.enemies[0].stun=50;p.run.objects.push({type:'chest',x:9,y:9});fs.writeFileSync('output/final-cut/qa-v010-sight.json',JSON.stringify(p));
console.log(JSON.stringify({checks,failures:0,fullPlaythroughs:0}));
