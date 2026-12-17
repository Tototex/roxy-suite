/* Travel repeats independently of operating-system keyboard-repeat settings. */
(function(root){
  "use strict";
  function create(step, safe, timers={setTimeout:(fn,ms)=>setTimeout(fn,ms),clearTimeout:id=>clearTimeout(id)}) {
    let direction=null,timer;
    function stop(){direction=null;if(timer!==undefined)timers.clearTimeout(timer);timer=undefined;}
    function repeat(){
      if(!direction||!safe()){stop();return;}
      if(!step(direction)){stop();return;}
      if(!direction)return;
      timer=timers.setTimeout(repeat,125);
    }
    return {
      down(value,isRepeat=false){
        if(isRepeat)return;
        stop();direction=value;
        if(step(value)&&direction&&safe())timer=timers.setTimeout(repeat,300);else stop();
      },
      up:stop,stop,
    };
  }
  function holdAction(tap, hold, delay=350, timers={setTimeout:(fn,ms)=>setTimeout(fn,ms),clearTimeout:id=>clearTimeout(id)}) {
    let pressed=false,held=false,timer;
    function cancel(){pressed=false;held=false;if(timer!==undefined)timers.clearTimeout(timer);timer=undefined;}
    return {
      down(repeat=false){
        if(repeat||pressed)return;
        pressed=true;held=false;
        timer=timers.setTimeout(()=>{timer=undefined;if(pressed){held=true;hold();}},delay);
      },
      up(){if(!pressed)return;const shouldTap=!held;cancel();if(shouldTap)tap();},
      cancel,
    };
  }
  if(typeof module!=="undefined"&&module.exports)module.exports={create,holdAction};else root.FinalCutInput={create,holdAction};
})(typeof window!=="undefined"?window:globalThis);
