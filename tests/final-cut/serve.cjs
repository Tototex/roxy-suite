const http = require("node:http"),
  fs = require("node:fs"),
  path = require("node:path");
const base = path.resolve(__dirname, "../../includes/modules/arcade/final-cut");
let cloud = { revision: 0, payload: null }, board = [],
  failure = 0, testingEnabled=false, normalBackup=null;
http
  .createServer((req, res) => {
    const url = new URL(req.url, "http://127.0.0.1:8787"),
      name = decodeURIComponent(url.pathname);
    if(name==="/qa-effects"){
      res.setHeader("Content-Type","text/html");res.setHeader("Cache-Control","no-store");
      return res.end(fs.readFileSync(path.join(__dirname,"effects-preview.html")));
    }
    const json = (status, value) => {
      res.writeHead(status, {
        "Content-Type": "application/json",
        "Cache-Control": "no-store",
      });
      res.end(JSON.stringify(value));
    };
    if(name==="/qa/testing"){
      let body="";req.on("data",c=>body+=c);req.on("end",()=>{try{
        if(req.headers['x-wp-nonce']!=="local-qa")return json(403,{message:"Testing permission denied."});
        const b=JSON.parse(body);
        if(b.command==="enable"||b.command==="disable"){testingEnabled=b.command==="enable";return json(200,{enabled:testingEnabled});}
        if(b.command==="restore"){if(!normalBackup)return json(404,{message:"No normal backup."});testingEnabled=false;return json(200,{payload:normalBackup,enabled:false});}
        if(b.command!=="warp"||!testingEnabled)return json(403,{message:"Enable testing first."});
        const E=require("../../includes/modules/arcade/final-cut/engine.js");if(!E.valid(b.payload?.run)||!Number.isInteger(b.floor)||b.floor<1||b.floor>15)return json(400,{message:"Invalid warp."});
        if(!b.payload.run.practice)normalBackup=structuredClone(b.payload);return json(200,{allowed:true,floor:b.floor,runId:b.payload.run.runId});
      }catch{json(400,{message:"Invalid testing request."});}});return;
    }
    if (name === "/qa/control") {
      failure = Number(url.searchParams.get("failure")) || 0;
      if (url.searchParams.has("conflict")) cloud.revision++;
      return json(200, { failure, revision: cloud.revision });
    }
    if (name === "/qa/scores") {
      if(req.method === "GET") return json(200,{scores:board.filter(r=>r.difficulty===(url.searchParams.get("difficulty")||"standard"))});
      let body="";req.on("data",chunk=>body+=chunk);req.on("end",()=>{
        try {const request=JSON.parse(body),s=cloud.payload?.run,E=require("../../includes/modules/arcade/final-cut/engine.js");
          if(!s?.ended||s.practice||s.runId!==request.runId)return json(400,{message:"Save a finished normal take first."});
          board=[{player:"Local QA player",classId:s.classId,difficulty:s.difficulty,score:E.score(s),kills:s.kills,turns:s.turn,cleared:s.sceneResults.length,won:s.won}];
          json(200,{scores:board});
        }catch{json(400,{message:"Invalid score request"});}
      });return;
    }
    if (name === "/qa/save") {
      if (req.method === "GET")
        return json(
          failure || 200,
          failure ? { message: "Simulated QA outage" } : cloud,
        );
      let text = "";
      req.on("data", (chunk) => (text += chunk));
      req.on("end", () => {
        try {
          const data = JSON.parse(text);
          if (failure) return json(failure, { message: "Simulated QA outage" });
          if (data.revision !== cloud.revision)
            return json(409, { message: "QA competing take" });
          cloud = { revision: cloud.revision + 1, payload: data.payload };
          return json(200, { ok: true, revision: cloud.revision });
        } catch {
          return json(400, { message: "Invalid JSON" });
        }
      });
      return;
    }
    const file = path.resolve(
      base,
      "." + (name === "/" || name === "/qa" || name === "/qa-testing" ? "/index.html" : name),
    );
    if (!file.startsWith(base + path.sep)) {
      res.writeHead(403);
      return res.end();
    }
    fs.readFile(file, (err, body) => {
      if (err) {
        res.writeHead(404);
        return res.end("Not found");
      }
      res.setHeader(
        "Content-Type",
        {
          ".html": "text/html",
          ".js": "text/javascript",
          ".css": "text/css",
          ".svg": "image/svg+xml",
        }[path.extname(file)] || "application/octet-stream",
      );
      res.setHeader("Cache-Control", "no-store");
      if(name==="/qa-testing")body=body.toString().replace('<div id="app">',`<script>window.ROXY_FINAL_CUT={userId:2147483998,nonce:"local-qa",restUrl:"/qa/save",canTest:true,testingEnabled:${testingEnabled},testingUrl:"/qa/testing"};</script><div id="app">`);
      if (name === "/qa")
        body = body
          .toString()
          .replace(
            '<div id="app">',
            `<script>window.ROXY_FINAL_CUT={userId:${url.searchParams.has("fresh") ? 2147483997 : 2147483999},nonce:"local-qa",restUrl:"/qa/save"};</script><div id="app">`,
          );
      res.end(body);
    });
  })
  .listen(8787, "127.0.0.1", () => console.log("Local: http://127.0.0.1:8787"));
