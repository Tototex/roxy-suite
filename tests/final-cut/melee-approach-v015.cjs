const E=require('../../includes/modules/arcade/final-cut/engine.js'),fs=require('node:fs'),assert=require('node:assert/strict');let checks=0;const check=(v,m)=>{assert.ok(v,m);checks++;};
function arena(extra={},rules=4){const s=E.create('noir',1515,'standard',rules);s.grid.fill(1);s.seen.fill(1);s.player={x:10,y:10,shield:0};s.objects=s.objects.filter(o=>['exit','upstairs'].includes(o.type));s.enemies=[{id:'approach',name:'Test shade',kind:'shade',x:12,y:10,hp:100,maxHp:100,atk:10,range:1,xp:0,boss:false,alert:true,stun:0,phase:0,intent:null,armor:0,summoned:false,...extra}];return s;}
for(const kind of ['shade','rat','slime','sentinel']){const s=arena({kind}),hp=s.hp,r=E.act(s,{type:'move',dx:1,dy:0});check(s.hp<hp,'stepping into melee reach hurts immediately');check(s.player.x===11&&s.turn===1,'movement still completes and costs exactly one turn');check(r.effects.filter(e=>e.key==='enemy-'+kind).length===1,'one actual strike animation');check(!s.enemies[0].intent&&s.enemies[0].phase===1,'strike replaces rather than adds to normal action');check(E.valid(JSON.parse(JSON.stringify(s))),'resulting save remains valid');}
{
 const s=arena(),hp=s.hp;E.act(s,{type:'wait'});check(s.hp===hp&&s.enemies[0].x===11&&!s.enemies[0].intent,'guard lets ordinary foe approach without striking');E.act(s,{type:'wait'});check(s.hp===hp&&s.enemies[0].intent,'standing adjacent preserves normal windup');E.act(s,{type:'wait'});check(s.hp<hp&&hp-s.hp<E.armorDamage(10,E.stats(s).def),'continued guard mitigates the eventual strike');
}
for(const extra of [{range:4,kind:'paparazzi'},{kind:'ghoul'},{boss:true,kind:'boss'},{elite:'slasher',cooldown:0}]){
 const s=arena(extra),hp=s.hp;E.act(s,{type:'move',dx:1,dy:0});check(s.hp===hp,'ranged/reach/boss/rare windup does not become contact strike');check(!!s.enemies[0].intent,'original windup still created');
}
for(const tempo of ['runner','duelist']){const s=arena({tempo}),hp=s.hp,r=E.act(s,{type:'move',dx:1,dy:0});check(hp-s.hp===E.armorDamage(10,E.stats(s).def),'fast melee contact deals exactly one hit');check(r.effects.filter(e=>e.key==='enemy-'+tempo).length===1,'fast contact never doubles up');}
for(const extra of [{stun:1},{intent:{label:'STRIKE',tiles:[{x:10,y:10}]}},{intent:{label:'STRIKE',tiles:[{x:11,y:10}]}}]){
 const s=arena(extra),hp=s.hp,r=E.act(s,{type:'move',dx:1,dy:0});check(s.hp===(extra.intent?.tiles[0].x===11?hp-E.armorDamage(10,E.stats(s).def):hp),'stun and existing target commitment keep their timing');check(r.effects.filter(e=>e.key.startsWith('enemy-')).length<=1,'no second strike after queued attack');
}
{
 const s=arena(),hp=s.hp;E.act(s,{type:'move',dx:0,dy:1});check(s.hp===hp,'moving without entering reach does not trigger contact damage');
 const old=arena({},2),oldHp=old.hp;E.act(old,{type:'move',dx:1,dy:0});check(old.hp===oldHp&&old.enemies[0].intent,'classic rules keep their old timing');
 const blocked=arena();blocked.grid[10*blocked.w+11]=0;const before=JSON.stringify(blocked);check(!E.act(blocked,{type:'move',dx:1,dy:0}).ok&&JSON.stringify(blocked)===before,'blocked moves do not spend an enemy turn');
}
const s=arena();s.enemies[0].name='Silver-screen shade';fs.writeFileSync('output/final-cut/qa-v015-melee.json',JSON.stringify({version:1,run:s,meta:{runs:0,bestFloor:0,victories:0,stars:0,recorded:[]},settings:{music:false,sound:false}}));
// Compare protected attack families against the actual pre-change engine.
const Old=require('../../output/final-cut/v014-final-baseline/engine.js'),copy=x=>JSON.parse(JSON.stringify(x));
const sequence=[{type:'move',dx:1,dy:0},{type:'wait'},{type:'move',dx:0,dy:1},{type:'wait'},{type:'wait'}];
for(const seed of [arena({kind:'paparazzi',range:4}),arena({kind:'ghoul'}),... [5,10,15].flatMap(floor=>[0,1,2].map(phase=>{const r=copy(s);r.floor=floor;r.enemies[0].boss=true;r.enemies[0].kind='boss';r.enemies[0].phase=phase;if(floor===15)for(let i=0;i<2;i++)r.enemies.push({...r.enemies[0],id:"idle"+i,boss:false,summoned:true,kind:"shade",x:1,y:1+i,stun:99});return r;}))]){
 const old=copy(seed),next=copy(seed);for(const a of sequence){const before=Old.act(old,a),after=E.act(next,a);check(JSON.stringify(next)===JSON.stringify(old),'ranged/reach/all boss phases match pre-change state exactly');check(JSON.stringify(after)===JSON.stringify(before),'ranged/reach/all boss effects and timing match exactly');}
}
console.log(JSON.stringify({checks,failures:0,fullPlaythroughs:0}));
