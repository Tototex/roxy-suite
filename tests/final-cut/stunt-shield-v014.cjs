const E=require('../../includes/modules/arcade/final-cut/engine.js'),assert=require('node:assert/strict');let checks=0;const check=(v,m)=>{assert.ok(v,m);checks++;};
for(const [level,shield] of [[1,6],[3,6],[4,7],[6,7],[7,8],[9,8],[10,9],[20,9]]){
 const s=E.create('stunt',7);s.enemies=[];s.level=level;const hp=s.hp,mp=s.mp;check(E.act(s,{type:'skill'}).ok,'Second Take succeeds');check(s.player.shield===shield,'shield scales at exact level thresholds');check(s.hp===hp&&s.mp===mp-E.castCost(s,'skill'),'no extra health or focus');check(s.primed===1,'melee synergy stays primed');const before=s.player.shield;s.mp=s.maxMp;E.act(s,{type:'skill'});check(s.player.shield===before,'shield refreshes rather than stacks');check(E.classInfo(s).description.includes(`${shield} shield`),'class text reflects actual shield');check(E.passiveInfo(s).text.includes(`${shield} shield`),'passive text reflects actual shield');
}
for(const rules of [1,2]){const s=E.create('stunt',7,'standard',rules);s.enemies=[];s.level=10;E.act(s,{type:'skill'});check(s.player.shield===8,'classic shield rules unchanged');}
check(E.classInfo({rules:4,classId:'stunt'}).description.includes('6 shield'),'casting preview defaults to level one');
console.log(JSON.stringify({checks,failures:0}));
