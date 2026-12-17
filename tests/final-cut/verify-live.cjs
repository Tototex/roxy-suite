"use strict";
const fs=require("node:fs"),crypto=require("node:crypto");
(async()=>{
 const url="https://newportroxy.com/roxy-arcade/?roxy_game=final-cut",r=await fetch(url,{cache:"no-store"}),html=await r.text(),assets=[];
 if(r.status!==200)throw Error("Game route failed");
 for(const file of ["app.js","engine.js","style.css","input.js","art.js","music.js","icon.svg"]){
   const match=[...html.matchAll(/(?:src|href)=["']([^"']+)["']/g)].map(m=>m[1].replaceAll("&amp;","&")).find(u=>u.includes('/final-cut/'+file+'?'));
   if(!match)throw Error("Missing versioned asset "+file);
   const u=new URL(match,url),a=await fetch(u,{cache:"no-store"}),bytes=Buffer.from(await a.arrayBuffer()),local=fs.readFileSync('includes/modules/arcade/final-cut/'+file);
   if(a.status!==200||!bytes.equals(local))throw Error("Live asset mismatch "+file);
   assets.push({file,status:a.status,version:u.searchParams.get('v'),sha256:crypto.createHash('sha256').update(bytes).digest('hex')});
 }
 const guest=await fetch('https://newportroxy.com/wp-json/roxy/v1/final-cut/save');if(guest.status!==401)throw Error("Unexpected guest save status");
 const configMatch=html.match(/window\.ROXY_FINAL_CUT=(\{.*?\});<\/script>/s),config=configMatch?JSON.parse(configMatch[1]):null;
 if(config?.canTest!==false||config.testingEnabled!==false||config.testingUrl!=="")throw Error("Private testing configuration exposed to guest");
 const testing=await fetch('https://newportroxy.com/wp-json/roxy/v1/final-cut/testing',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({command:'enable'})});
 if(testing.status!==401)throw Error("Guest testing endpoint not protected");
 const result={page:r.status,assets,privateGuestSave:guest.status,privateGuestTesting:testing.status,privateTestingControls:false,fullPlaythroughs:0};
 fs.writeFileSync(process.argv[2]||'output/final-cut/v07-live-verification.json',JSON.stringify(result,null,2));
 console.log(JSON.stringify({page:r.status,matchingVersionedAssets:assets.length,privateGuestSave:guest.status,privateGuestTesting:testing.status}));
})().catch(e=>{console.error(e.message);process.exitCode=1;});
