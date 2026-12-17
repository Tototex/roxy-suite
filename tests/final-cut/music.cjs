"use strict";
const assert=require("node:assert/strict"),M=require("../../includes/modules/arcade/final-cut/music.js");
let checks=0,starts=0,stops=0,clears=0,clock=0,tick;
const check=(v,m)=>{assert.ok(v,m);checks++;};
class Context{
 constructor(){this.state="suspended";this.destination={};this.currentTime=clock;}
 async resume(){this.state="running";}
 createGain(){return{gain:{value:0,setValueAtTime(){},linearRampToValueAtTime(){},exponentialRampToValueAtTime(){}},connect(){},disconnect(){}};}
 createOscillator(){return{frequency:{value:0},connect(){},disconnect(){},start(){starts++;},stop(){stops++;}};}
}
(async()=>{
 const player=M.create(Context,{setInterval(f){tick=f;return 1;},clearInterval(){clears++;}});
 check(M.melody.length===64&&M.bass.length===8,"original eight-bar composition is complete");
 check(M.frequency(69)===440,"note tuning correct");
 check(M.melody.every(n=>n===0||n>=48&&n<=90),"melody stays in intended audible range");
 check(!player.status().playing&&starts===0,"no autoplay before opt-in");
 await player.setEnabled(true);check(player.status().playing&&starts>0,"enabling schedules actual voices");
 const count=starts;await player.setHidden(true);check(!player.status().playing&&clears===1,"background tab silences and cancels timer");tick();check(starts===count,"hidden tab does not schedule notes");
 await player.setHidden(false);check(player.status().playing,"previous preference resumes on return");
 player.setScene(15);await player.setEnabled(false);check(!player.status().enabled&&!player.status().playing&&stops>=starts,"off stops every scheduled voice immediately");
 tick();check(!player.status().playing,"old timer cannot restart disabled music");
 console.log(JSON.stringify({checks,voicesScheduled:starts,failures:0}));
})().catch(e=>{console.error(e);process.exit(1);});
