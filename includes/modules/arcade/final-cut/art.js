/* All silhouettes, tiles, props, portraits and scenery are original pixel drawings. */
(function (root) {
  "use strict";
  const colors = {
    stunt: "#dca555",
    illusion: "#b79be9",
    noir: "#76bac6",
    scream: "#ec8fa7",
    director: "#a6cb8a",
  };
  function sprite(ctx, kind, x, y, size = 32, frame = 0) {
    ctx.save();
    ctx.translate(Math.round(x), Math.round(y));
    ctx.scale(size / 16, size / 16);
    const r = (x, y, w, h, c) => {
      ctx.fillStyle = c;
      ctx.fillRect(x, y, w, h);
    };
    const c = colors[kind] || "#b7acc0";
    r(3, 13, 10, 2, "#080c14aa");
    if(kind==="runner"){
      r(4,5,8,6,"#66c9b5");r(7,2,6,4,"#c4ead0");r(10,3,2,1,"#213b48");r(3,10,9,3,"#397974");
      r(frame%2?1:4,13,5,2,"#c4ead0");r(frame%2?10:8,12,5,2,"#c4ead0");r(1,6,3,1,"#a5ffee");r(0,9,3,1,"#7ecfbf");
      r(5,5,2,5,"#e9d28c");r(3,3,5,2,"#44615f");
    }
    if(kind==="duelist"){
      r(5,2,7,5,"#d5c5c9");r(4,7,9,6,"#70577c");r(6,4,6,1,"#283348");r(5,13,2,2,"#adbac8");r(10,13,2,2,"#adbac8");
      r(1,4,2,8,"#b3f5eb");r(0,3,2,2,"#efffe5");r(14,4,2,8,"#b3f5eb");r(13,3,2,2,"#efffe5");r(3,9,2,3,"#d5c5c9");r(12,9,2,3,"#d5c5c9");
    }
    if (colors[kind]) {
      const bob = frame % 2 ? 0 : 1;
      ctx.translate(0, -bob);
      r(5, 12, 2, 3, "#242733");
      r(9, 12, 2, 3, "#242733");
      r(4, 7, 8, 5, c);
      r(6, 3, 5, 4, "#e5ba92");
      r(6, 2, 5, 2, "#43352e");
      r(10, 4, 1, 1, "#202b38");
      r(3, 8, 2, 3, "#e5ba92");
      r(12, 8, 1, 3, "#e5ba92");
      r(6, 8, 1, 4, "#fff4d1");
      if (kind === "stunt") {
        r(7, 8, 3, 2, "#695138");
        r(12, 5, 2, 7, "#bfb4a0");
        r(12, 5, 2, 2, "#f2e5bb");
      }
      if (kind === "illusion") {
        r(4, 5, 8, 1, c);
        r(6, 1, 5, 4, "#7757a1");
        r(7, 0, 2, 2, "#b79be9");
        r(13, 4, 1, 9, "#a78857");
        r(12, 3, 3, 3, "#b5f2e1");
        r(13, 3, 1, 1, "#fff");
      }
      if (kind === "noir") {
        r(3, 4, 10, 1, "#47636a");
        r(5, 1, 6, 3, "#56747b");
        r(11, 8, 4, 2, "#b9b9af");
        r(11, 10, 1, 2, "#444d54");
      }
      if (kind === "scream") {
        r(5, 2, 2, 6, "#d8c098");
        r(11, 2, 1, 7, "#d8c098");
        r(4, 11, 8, 2, "#a94867");
        r(13, 5, 1, 6, "#d6e5f2");
      }
      if (kind === "director") {
        r(5, 1, 7, 2, "#282e31");
        r(6, 5, 5, 1, "#282e31");
        r(10, 8, 5, 4, "#252c35");
        r(10, 8, 5, 1, "#e9e6cd");
        r(11, 9, 1, 1, "#e9e6cd");
        r(13, 9, 1, 1, "#e9e6cd");
      }
    } else if (kind === "rat") {
      r(3, 8, 10, 5, "#9f7960");
      r(4, 6, 3, 3, "#b89d6e");
      r(9, 6, 3, 3, "#b89d6e");
      r(4, 9, 2, 2, "#f0de9d");
      r(10, 9, 2, 2, "#f0de9d");
      r(6, 12, 4, 1, "#d8c29a");
      r(13, 9, 2, 1, "#9f7960");
      r(2, 5, 2, 2, "#ece4ac");
    } else if (kind === "paparazzi") {
      r(5, 3, 6, 5, "#9c91ac");
      r(4, 8, 8, 5, "#665875");
      r(4, 11, 2, 3, "#3a354e");
      r(10, 11, 2, 3, "#3a354e");
      r(7, 6, 7, 4, "#303c49");
      r(9, 6, 3, 3, "#a5dfd8");
      r(10, 6, 1, 2, "#ecfff0");
      r(6, 4, 2, 1, "#d7bcd7");
      r(12, 4, 2, 2, "#f2d995");
    } else if (kind === "shade") {
      r(6, 2, 5, 3, "#afc9cb");
      r(4, 5, 8, 5, "#71949f");
      r(3, 9, 10, 3, "#52717f");
      r(4, 12, 2, 2, "#71949f");
      r(7, 12, 2, 1, "#71949f");
      r(11, 12, 2, 2, "#71949f");
      r(6, 5, 2, 2, "#1d283b");
      r(10, 5, 2, 2, "#1d283b");
      r(8, 8, 2, 2, "#afc9cb");
    } else if (kind === "slime") {
      r(4, 5, 8, 2, "#85ad7b");
      r(2, 7, 12, 5, "#61946e");
      r(3, 12, 10, 2, "#497760");
      r(5, 6, 3, 2, "#b3cf96");
      r(5, 9, 2, 2, "#20383d");
      r(10, 9, 2, 2, "#20383d");
      r(7, 12, 3, 1, "#bfd39e");
    } else if (kind === "ghoul") {
      r(5, 2, 7, 5, "#a5a289");
      r(3, 7, 10, 6, "#715d66");
      r(2, 8, 2, 5, "#a5a289");
      r(13, 8, 2, 4, "#a5a289");
      r(5, 12, 2, 3, "#48434c");
      r(10, 12, 2, 3, "#48434c");
      r(6, 4, 2, 2, "#433d4b");
      r(10, 4, 2, 2, "#433d4b");
      r(8, 7, 2, 2, "#c7bc9e");
    } else if (kind === "sentinel") {
      r(5, 1, 7, 5, "#d6b76c");
      r(3, 6, 11, 7, "#9e5d6f");
      r(5, 13, 3, 2, "#554353");
      r(10, 13, 3, 2, "#554353");
      r(4, 6, 9, 2, "#e1bd76");
      r(7, 3, 4, 1, "#3d334a");
      r(13, 3, 2, 11, "#d6b76c");
    } else if (kind === "boss") {
      r(2, 5, 12, 8, "#7c4864");
      r(4, 2, 8, 7, "#d1b982");
      r(3, 0, 2, 4, "#efc86f");
      r(7, 1, 2, 3, "#efc86f");
      r(11, 0, 2, 4, "#efc86f");
      r(5, 5, 2, 2, "#dd6d80");
      r(10, 5, 2, 2, "#dd6d80");
      r(6, 9, 5, 1, "#493447");
      r(0, 7, 3, 5, "#b09464");
      r(13, 7, 3, 5, "#b09464");
      r(4, 13, 3, 2, "#b09464");
      r(10, 13, 3, 2, "#b09464");
    }
    if (kind === "censor") {
      r(3, 7, 11, 7, "#54636e");
      r(5, 3, 7, 5, "#bec8ba");
      r(2, 3, 13, 2, "#353e50");
      r(5, 0, 7, 3, "#50616e");
      r(5, 5, 7, 2, "#222d3a");
      r(0, 9, 4, 3, "#acb5a7");
      r(13, 9, 3, 3, "#acb5a7");
      r(6, 8, 2, 5, "#d7c693");
      r(9, 9, 5, 2, "#a64c64");
      r(4, 14, 3, 2, "#293846");
      r(11, 14, 3, 2, "#293846");
    }
    if (kind === "projector") {
      r(4, 5, 8, 7, "#5b4c76"); r(3, 4, 10, 2, "#c1a8d9");
      r(3, 0, 5, 4, "#8c799f"); r(9, 0, 5, 4, "#8c799f");
      r(4, 1, 2, 2, "#26263b"); r(10, 1, 2, 2, "#26263b");
      r(9, 6, 5, 4, "#cfb5e8"); r(11, 7, 3, 2, frame % 2 ? "#f7e8ad" : "#b7f0dd");
      r(6, 12, 1, 3, "#b4a591"); r(10, 12, 1, 3, "#b4a591");
      r(5, 14, 2, 1, "#d4c5ad"); r(10, 14, 2, 1, "#d4c5ad");
    }
    if (kind === "slasher") {
      r(5, 2, 7, 6, "#d5c9b4"); r(6, 4, 2, 1, "#382b49"); r(10, 4, 1, 1, "#382b49");
      r(7, 6, 3, 1, "#a06983"); r(4, 8, 9, 5, "#57415f");
      r(5, 13, 2, 2, "#30283e"); r(10, 13, 2, 2, "#30283e");
      r(2, 6, 2, 7, "#c7dfe0"); r(1, 5, 2, 6, "#e3f2e9");
      r(2, 12, 2, 2, "#af987b"); r(12, 9, 2, 3, "#d5c9b4");
    }
    if (kind === "horror") {
      r(3, 2, 10, 5, "#8d9c70");
      r(1, 6, 14, 7, "#657e62");
      r(3, 13, 4, 2, "#87946c");
      r(10, 13, 4, 2, "#87946c");
      r(0, 3, 3, 7, "#b0b980");
      r(13, 2, 3, 7, "#b0b980");
      r(4, 4, 3, 3, "#e5d68e");
      r(10, 4, 3, 3, "#e5d68e");
      r(5, 5, 1, 2, "#36434a");
      r(11, 5, 1, 2, "#36434a");
      r(4, 9, 8, 3, "#353d46");
      for (let i = 0; i < 4; i++) r(4 + i * 2, 9, 1, 1, "#e6d9b0");
      r(4, 12, 8, 1, "#aa7d73");
    }
    ctx.restore();
  }
  function tile(ctx, x, y, size, wall, theme, variant) {
    const palettes = [
        ["#202c32", "#28373c", "#36474a", "#526160", "#ad9057"],
        ["#263133", "#2d3c3c", "#414c48", "#637462", "#8f9b69"],
        ["#302c3b", "#3b3447", "#52495c", "#706477", "#c5a269"],
      ],
      p = palettes[theme];
    ctx.save();
    ctx.translate(x, y);
    ctx.scale(size / 16, size / 16);
    const r = (x, y, w, h, c) => {
      ctx.fillStyle = c;
      ctx.fillRect(x, y, w, h);
    };
    if (wall) {
      r(0, 0, 16, 16, "#121b24");
      r(0, 0, 16, 12, p[2]);
      r(0, 1, 16, 1, p[3]);
      r(0, 6, 16, 1, p[0]);
      r(variant % 2 ? 4 : 10, 1, 1, 5, p[0]);
      r(variant % 2 ? 11 : 5, 7, 1, 5, p[0]);
      r(0, 12, 16, 3, p[0]);
      if (variant % 17 === 0) {
        r(6, 2, 4, 6, "#574a35");
        r(7, 3, 2, 4, p[4]);
        r(7, 3, 2, 2, "#f1d494");
      }
      if (variant % 23 === 0) {
        // A miniature movie poster framed directly into the soundstage wall.
        r(4, 1, 8, 10, "#af9265");
        r(5, 2, 6, 8, ["#536d78", "#788769", "#865975"][theme]);
        r(7, 3, 2, 2, "#dfc18b");
        r(6, 6, 4, 2, "#25313c");
        r(6, 9, 4, 1, "#c4af86");
      }
    } else {
      r(0, 0, 16, 16, p[0]);
      r(0, 0, 15, 15, p[1]);
      r(1, 0, 14, 1, "#ffffff05");
      if (variant % 5 === 0) r(3, 5, 4, 1, p[2]);
      if (variant % 11 === 0) {
        r(10, 9, 1, 3, p[0]);
        r(11, 11, 3, 1, p[0]);
      }
      if (variant % 19 === 0) {
        r(3, 2, 2, 1, p[3]);
        r(8, 12, 1, 1, p[3]);
      }
      if (variant % 31 === 0) {
        // Discarded film strip: scenery, never a collision or hidden hazard.
        r(2, 8, 11, 4, "#151e29");
        for (let i = 0; i < 3; i++) {
          r(3 + i * 3, 9, 2, 2, "#55605b");
          r(3 + i * 3, 8, 1, 1, "#adb08d");
          r(3 + i * 3, 12, 1, 1, "#adb08d");
        }
      }
      if (theme === 0 && variant % 17 === 0) {
        r(5, 5, 6, 1, "#bda55e66");
        r(7, 3, 1, 5, "#bda55e66");
      }
      if (theme === 1 && variant % 13 === 0) {
        r(2, 5, 7, 4, "#71885944");
        r(5, 9, 6, 2, "#71885944");
      }
    }
    ctx.restore();
  }
  function prop(ctx, type, x, y, size, time = 0) {
    ctx.save();
    ctx.translate(x, y);
    ctx.scale(size / 16, size / 16);
    const r = (x, y, w, h, c) => {
      ctx.fillStyle = c;
      ctx.fillRect(x, y, w, h);
    };
    r(3, 13, 10, 2, "#080c1466");
    if (type === "chest") {
      r(3, 7, 11, 7, "#986d43");
      r(3, 5, 11, 4, "#c49a56");
      r(4, 5, 9, 1, "#eed08b");
      r(5, 6, 1, 7, "#604e3b");
      r(11, 6, 1, 7, "#604e3b");
      r(8, 8, 2, 3, "#f4d896");
    }
    if (type === "gold") {
      r(4, 9, 7, 4, "#cfa951");
      r(7, 6, 5, 4, "#e8c878");
      r(5, 9, 4, 1, "#ffe1a1");
      r(8, 6, 3, 1, "#ffe1a1");
    }
    if (type === "potion") {
      r(7, 3, 3, 2, "#b4a184");
      r(7, 5, 3, 3, "#c5d2cd");
      r(5, 8, 7, 5, "#ad5571");
      r(6, 8, 2, 3, "#e795ad");
      r(6, 13, 5, 1, "#5b3e58");
    }
    if (type === "concession") {
      r(1, 3, 14, 3, "#e9ce95");
      for (let i = 0; i < 7; i++) r(1 + i * 2, 3, 1, 3, "#a85b70");
      r(2, 6, 1, 6, "#a58d65"); r(13, 6, 1, 6, "#a58d65");
      r(3, 10, 10, 5, "#623e4b"); r(2, 10, 12, 1, "#f1d9a2");
      r(5, 7, 3, 3, "#e9ce95"); r(4, 7, 5, 1, "#fff0c6");
      r(10, 7, 2, 3, "#8dd8d0"); r(11, 5, 1, 2, "#f0e1bc");
      r(6, 12, 4, 1, "#e9ce95");
    }
    if (type === "fountain") {
      r(3, 10, 11, 4, "#637e7b");
      r(4, 9, 9, 3, "#7bc8b8");
      r(7, 4, 3, 6, "#93e8d2");
      r(6, 3, 5, 2, "#def4d9");
      r(8, 6, 1, 5, "#dbfff1");
    }
    if (type === "book") {
      r(3, 6, 6, 7, "#d5c9a4");
      r(9, 5, 5, 7, "#b9ae96");
      r(3, 6, 1, 7, "#ac7b88");
      r(9, 6, 1, 7, "#735b73");
      r(5, 8, 2, 1, "#8c7b74");
      r(5, 10, 2, 1, "#8c7b74");
    }
    if (type === "upstairs") {
      r(2,3,12,11,"#254754");
      for(let i=0;i<4;i++){
        r(3+i,11-i*2,10-i*2,1,"#8dd8e8");
        r(3+i,12-i*2,10-i*2,1,"#507d91");
      }
      r(7,1,3,1,"#d5fcff");r(6,2,5,1,"#d5fcff");r(8,3,1,3,"#d5fcff");
    }
    if (type === "exit") {
      r(2, 3, 12, 11, "#58452d");
      for (let i = 0; i < 4; i++) {
        r(3 + i, 5 + i * 2, 10 - i * 2, 1, "#e6c17e");
        r(3 + i, 6 + i * 2, 10 - i * 2, 1, "#8e754d");
      }
      r(7, 0, 3, 2, "#ffe7a9");
      r(8, 2, 1, 3, "#ffe7a9");
    }
    ctx.restore();
  }
  function poster(canvas) {
    const c = canvas.getContext("2d");
    canvas.width = 720;
    canvas.height = 560;
    c.imageSmoothingEnabled = false;
    const r = (x, y, w, h, col) => {
      c.fillStyle = col;
      c.fillRect(x, y, w, h);
    };
    r(0, 0, 720, 560, "#101a23");
    const g = c.createLinearGradient(0, 0, 0, 560);
    g.addColorStop(0, "#172d36");
    g.addColorStop(0.7, "#273d40");
    g.addColorStop(1, "#101b24");
    c.fillStyle = g;
    c.fillRect(0, 0, 720, 560);
    for (let i = 0; i < 70; i++)
      r(
        (i * 97 + 13) % 720,
        (i * 53 + 11) % 300,
        2,
        2,
        i % 3 ? "#748e8b" : "#ead6a4",
      );
    r(550, 52, 52, 52, "#d8d0a6");
    r(540, 54, 38, 39, "#1b3038");
    // Distant sound stages and water tower.
    for (let i = 0; i < 10; i++) {
      const h = 40 + ((i * 43) % 110);
      r(i * 84, 285 - h, 80, h, "#192a32");
      for (let j = 0; j < 3; j++)
        r(i * 84 + 12 + j * 19, 289 - h, 5, 8, "#7a7960");
    }
    r(77, 110, 50, 43, "#394b48");
    r(72, 106, 60, 8, "#53605a");
    r(82, 153, 4, 70, "#344440");
    r(118, 153, 4, 70, "#344440");
    // Theater facade, curtains and marquee.
    r(150, 180, 420, 280, "#26333a");
    r(166, 190, 388, 225, "#384449");
    r(188, 221, 344, 195, "#141e29");
    r(195, 226, 74, 185, "#684353");
    r(451, 226, 74, 185, "#684353");
    for (let i = 0; i < 5; i++) {
      r(198 + i * 14, 229, 5, 180, "#865266");
      r(455 + i * 14, 229, 5, 180, "#865266");
    }
    r(270, 231, 180, 182, "#21353d");
    const beam = c.createLinearGradient(360, 240, 360, 420);
    beam.addColorStop(0, "#b4e0ce22");
    beam.addColorStop(1, "#b4e0ce00");
    c.fillStyle = beam;
    c.beginPath();
    c.moveTo(353, 240);
    c.lineTo(250, 420);
    c.lineTo(475, 420);
    c.lineTo(367, 240);
    c.fill();
    r(171, 168, 378, 66, "#b48a51");
    r(178, 175, 364, 52, "#233039");
    r(185, 181, 350, 40, "#dbc899");
    c.textAlign = "center";
    c.fillStyle = "#3e3931";
    c.font = "bold 29px Georgia";
    c.fillText("ROXY  PICTURES", 360, 211);
    for (let i = 0; i < 24; i++) {
      r(174 + i * 16, 170, 3, 3, "#ffe2a0");
      r(174 + i * 16, 229, 3, 3, "#ffe2a0");
    }
    r(162, 413, 397, 13, "#7e8270");
    r(146, 426, 429, 12, "#515f5c");
    r(125, 438, 472, 12, "#394c4b");
    // Rain-slick pavement, film strips and cast.
    for (let i = 0; i < 60; i++)
      r(
        (i * 113) % 720,
        460 + ((i * 19) % 100),
        18 + (i % 4) * 13,
        2,
        i % 4 ? "#273c43" : "#626c5c",
      );
    for (let i = 0; i < 5; i++)
      sprite(
        c,
        ["noir", "scream", "stunt", "illusion", "director"][i],
        240 + i * 42,
        395 + (i % 2) * 5,
        48,
        i % 2,
      );
    r(30, 330, 30, 125, "#25383d");
    r(25, 325, 40, 12, "#63766b");
    r(36, 290, 19, 37, "#d0b676");
    r(39, 294, 13, 29, "#e9d797");
    r(651, 330, 6, 140, "#3d5150");
    r(640, 315, 28, 22, "#bbac7b");
    r(644, 318, 20, 15, "#e5d4a0");
    c.strokeStyle = "#dfc79833";
    c.strokeRect(13.5, 13.5, 693, 533);
  }
  // Original pixel effects. Coordinates stay in world space as the camera moves.
  const effectKeys=["stunt","illusion","noir","scream","director","flare","freeze","mend","flash",
    "enemy-paparazzi","enemy-shade","enemy-rat","enemy-ghoul","enemy-slime","enemy-sentinel","enemy-boss",
    "enemy-projector","enemy-slasher","enemy-censor","enemy-horror","enemy-executive","enemy-summon",
    "enemy-censor-beam","enemy-censor-ring","enemy-horror-toxic","enemy-horror-howl","enemy-executive-sweep","enemy-executive-cast",
    "enemy-runner","enemy-duelist","death-mob","death-censor","death-horror","death-executive","reinforcement"];
  function effect(ctx,event,view,progress,reduced=false) {
    const p=reduced?0.6:progress, enemy=event.key.startsWith("enemy-"),key=event.key,
      point=v=>({x:(v.x-view.x)*32+16,y:(v.y-view.y)*32+16}),a=point(event.from),b=point(event.to),
      palette={stunt:"#ffc56f",illusion:"#d6aeff",noir:"#a9eaff",scream:"#ffa3cc",director:"#b8f5aa",flare:"#ffd788",freeze:"#9eeaff",mend:"#9bffd3",flash:"#fff2d0"},
      col=palette[key]||({"enemy-projector":"#ddb0ff","enemy-slime":"#b6ed80","enemy-shade":"#b5a8ed","enemy-censor":"#ff729b","enemy-executive":"#ffcf71"}[key]||"#ffa394");
    ctx.save();ctx.globalAlpha=reduced?0.9:Math.min(1,(1-progress)*2.8);ctx.fillStyle=col;
    const dot=(x,y,size=3)=>ctx.fillRect(Math.round(x),Math.round(y),size,size);
    const line=(x,y,xx,yy,width=3)=>{const n=Math.max(1,Math.ceil(Math.hypot(xx-x,yy-y)/3));for(let i=0;i<=n;i++)dot(x+(xx-x)*i/n,y+(yy-y)*i/n,width);};
    const box=(x,y,w,h,width=3)=>{line(x,y,x+w,y,width);line(x+w,y,x+w,y+h,width);line(x+w,y+h,x,y+h,width);line(x,y+h,x,y,width);};
    const diamond=(at,r)=>{line(at.x,at.y-r,at.x+r,at.y);line(at.x+r,at.y,at.x,at.y+r);line(at.x,at.y+r,at.x-r,at.y);line(at.x-r,at.y,at.x,at.y-r);};
    const cross=(at,r)=>{ctx.fillRect(Math.round(at.x-r),Math.round(at.y-3),r*2+6,6);ctx.fillRect(Math.round(at.x-3),Math.round(at.y-r),6,r*2);};
    const impact=(at,r)=>{for(let i=0;i<8;i++){const ang=i*Math.PI/4;line(at.x+Math.cos(ang)*r/2,at.y+Math.sin(ang)*r/2,at.x+Math.cos(ang)*r,at.y+Math.sin(ang)*r);}};
    const tiles=event.tiles.map(point),wave=12+p*80;
    if(key==="reinforcement"){
      for(let i=0;i<4;i++){const ang=i*Math.PI/2,r=24+p*12;const x=a.x+Math.cos(ang)*r,y=a.y+Math.sin(ang)*r;box(x-3,y-6,6,12,2);dot(x+4,y+5,3);}
      diamond(a,18);
    }else if(key.startsWith("death-")) {
      const boss=key!=="death-mob",collapse=reduced?0.5:Math.min(1,p*3),fade=reduced?1:Math.max(0,1-Math.max(0,p-0.5)*2);
      ctx.save();ctx.globalAlpha*=fade;ctx.translate(a.x,a.y+16);ctx.scale(1+collapse*0.3,1-collapse*0.5);
      const corpseSize=boss?48:32;
      sprite(ctx,event.sprite||({"death-censor":"censor","death-horror":"horror","death-executive":"boss"}[key]||"shade"),-corpseSize/2,-corpseSize,corpseSize,1);ctx.restore();
      if(!boss){ctx.restore();return;}
      ctx.fillStyle=key==="death-censor"?"#ffadc9":key==="death-horror"?"#cfed99":"#ffe2a0";
      if(key==="death-censor"){
        // Censor bars tear into film perforations and spiral away.
        for(let i=0;i<12;i++){const ang=i*Math.PI/6+p*2,r=12+p*95,x=a.x+Math.cos(ang)*r,y=a.y+Math.sin(ang)*r;box(x-7,y-4,14,8,2);dot(x-4,y-2,2);dot(x+3,y-2,2);}
        diamond(a,18+p*44);
      }else if(key==="death-horror"){
        // Practical rubber monster collapses into slime and escaping ghost lights.
        for(let i=0;i<14;i++){const ang=i*2.4,r=8+p*64;dot(a.x+Math.cos(ang)*r,a.y+16-Math.sin(p*Math.PI)*24+Math.sin(ang)*r/3,5+i%4);}
        for(let i=0;i<4;i++)diamond({x:a.x-27+i*18,y:a.y-p*76-i%2*9},4);
      }else{
        // Producer's crown breaks into gold fragments as contracts burn away.
        for(let i=0;i<10;i++){const ang=i*Math.PI/5;const x=a.x+Math.cos(ang)*(16+p*85),y=a.y+Math.sin(ang)*(16+p*50);box(x-5,y-7,10,14,2);line(x-3,y-2,x+3,y-2,1);}
        for(let i=0;i<5;i++){const x=a.x-25+i*12,y=a.y-20-p*65;line(x,y+12,x+5,y);line(x+5,y,x+11,y+12);}
        diamond(a,28+p*28);
      }
    } else if(key==="enemy-runner"){
      for(let i=0;i<4;i++){const q=i/4;line(a.x+(b.x-a.x)*q-8,a.y+(b.y-a.y)*q,b.x-8,b.y,2);}impact(b,8);
    } else if(key==="enemy-duelist"){
      const t=tiles[0]||b;
      if(p<0.7)line(t.x-20,t.y+20,t.x+20,t.y-20,5);
      if(p>0.3)line(t.x-20,t.y-20,t.x+20,t.y+20,5);
      if(p>0.4)impact(t,12+p*12);
    } else if(key==="stunt") { // Rotating impact arc plus a solid stunt shield.
      for(let i=0;i<7;i++){const ang=p*5+i*0.36;dot(a.x+Math.cos(ang)*34,a.y+Math.sin(ang)*34,6);}
      line(a.x-15,a.y-13,a.x+15,a.y-13);line(a.x-15,a.y-13,a.x-11,a.y+12);line(a.x+15,a.y-13,a.x+11,a.y+12);line(a.x-11,a.y+12,a.x,a.y+21);line(a.x,a.y+21,a.x+11,a.y+12);
    } else if(key==="illusion") { // A violet zigzag ray terminating in a prism.
      const dx=(b.x-a.x)/6,dy=(b.y-a.y)/6;for(let i=0;i<6;i++)line(a.x+dx*i,a.y+dy*i+(i%2?7:-7),a.x+dx*(i+1),a.y+dy*(i+1)+(i%2?-7:7));diamond(b,12+p*10);
    } else if(key==="noir") { // Muzzle star, travelling tracer, crosshair.
      impact(a,10);const q=Math.min(1,p*2);line(a.x+(b.x-a.x)*Math.max(0,q-0.4),a.y+(b.y-a.y)*Math.max(0,q-0.4),a.x+(b.x-a.x)*q,a.y+(b.y-a.y)*q,4);box(b.x-13,b.y-13,26,26,2);cross(b,4);
    } else if(key==="scream") { // Three expanding, broken sound rings.
      for(let j=0;j<3;j++){const r=8+((p+j/3)%1)*110;for(let i=0;i<24;i++){const ang=i*Math.PI/12;dot(a.x+Math.cos(ang)*r,a.y+Math.sin(ang)*r,4);}}
    } else if(key==="director") { // Clapperboard closes, film-frame corners stop time.
      box(a.x-19,a.y-12,38,27);line(a.x-19,a.y-12-12*(1-p),a.x+19,a.y-12);for(let i=-15;i<18;i+=9)line(a.x+i,a.y-12,a.x+i+5,a.y-18,4);
      for(let i=0;i<4;i++){const x=a.x+(i%2?1:-1)*wave,y=a.y+(i<2?-1:1)*wave;line(x,y,x+(i%2?-12:12),y);line(x,y,x,y+(i<2?12:-12));}
    } else if(key==="flare") { // A gold spotlight opens over a rising flame.
      line(b.x,b.y-66,b.x-26*p,b.y+15);line(b.x,b.y-66,b.x+26*p,b.y+15);for(let i=0;i<9;i++)dot(b.x-15+i*4,b.y-8-((i*13+Math.floor(p*24))%26),5);diamond(b,8+p*12);
    } else if(key==="freeze") { // Cyan frost ray and a six-armed snowflake.
      line(a.x,a.y,b.x,b.y,2);for(let i=0;i<6;i++){const ang=i*Math.PI/3,r=12+p*16;line(b.x,b.y,b.x+Math.cos(ang)*r,b.y+Math.sin(ang)*r);const c={x:b.x+Math.cos(ang)*r*0.6,y:b.y+Math.sin(ang)*r*0.6};line(c.x,c.y,c.x+Math.cos(ang+0.8)*9,c.y+Math.sin(ang+0.8)*9);}
    } else if(key==="mend") { // Mint crosses rise around the hero, with a healing wreath.
      for(let i=0;i<4;i++)cross({x:a.x-24+i*16,y:a.y+12-((p*50+i*11)%55)},4);diamond(a,20);
    } else if(key==="flash") { // Camera aperture and eight sharp radial rays.
      box(a.x-14,a.y-10,28,20);dot(a.x-9,a.y-16,9);diamond(a,7);impact(a,25+p*70);
    } else if(key==="enemy-projector") {
      for(const t of tiles){line(a.x,a.y,t.x,t.y,2);box(t.x-12,t.y-12,24,24,4);}dot(a.x-5,a.y-5,10);
    } else if(key==="enemy-slasher") {
      const t=tiles[tiles.length-1]||b;line(a.x,a.y,t.x,t.y,6);for(const v of tiles)line(v.x-9,v.y+12,v.x+9,v.y-12,3);
    } else if(key==="enemy-censor-beam") {
      ctx.fillStyle="#ff8ab5";for(const t of tiles){box(t.x-15,t.y-15,30,30,4);line(a.x,a.y,t.x,t.y,5+Math.floor((1-p)*10));for(let i=0;i<4;i++)dot(t.x-12+i*8,t.y-20-p*18,5);}impact(a,45+p*55);
    } else if(key==="enemy-censor-ring") {
      ctx.fillStyle="#ff8ab5";for(const t of tiles){box(t.x-14,t.y-14,28,28,4);line(t.x-12,t.y-5,t.x+12,t.y+5,8);}for(let j=0;j<3;j++)diamond(a,32+((p+j/3)%1)*100);
    } else if(key==="enemy-horror-toxic") {
      ctx.fillStyle="#b4ee78";for(const t of tiles){box(t.x-14,t.y-10,28,22,3);for(let i=0;i<4;i++){const h=(p*38+i*9)%36;dot(t.x-11+i*7,t.y+8-h,4+i%2);}}for(let j=0;j<3;j++)diamond(b,12+((p+j/3)%1)*60);
    } else if(key==="enemy-horror-howl") {
      ctx.fillStyle="#bc9aef";for(let j=0;j<4;j++){const r=12+((p+j/4)%1)*115;for(let i=0;i<28;i++){const ang=i*Math.PI/14;dot(a.x+Math.cos(ang)*r,a.y+Math.sin(ang)*r,5);}}for(const t of tiles)impact(t,12+p*15);
    } else if(key==="enemy-executive-sweep") {
      ctx.fillStyle="#ffdb87";for(const t of tiles){const y=t.y-55*(1-p);box(t.x-11,y-13,22,26,3);line(t.x-7,y-6,t.x+7,y-6,2);line(t.x-7,y+2,t.x+3,y+2,2);line(a.x,a.y,t.x,t.y,2);}impact(b,35+p*65);
    } else if(key==="enemy-executive-cast") {
      ctx.fillStyle="#ffdb87";for(let j=0;j<3;j++)diamond(a,20+((p+j/3)%1)*95);for(const t of tiles){line(t.x,t.y-85,t.x,t.y,4);box(t.x-14,t.y-14,28,28,3);}for(let i=0;i<7;i++)diamond({x:a.x-45+i*15,y:a.y-50-p*25},6);
    } else if(key==="enemy-censor") {
      for(const t of tiles){ctx.fillRect(t.x-13,t.y-5,26,10);box(t.x-14,t.y-14,28,28,2);}cross(b,22+p*8);
      for(let i=0;i<8;i++){const ang=i*Math.PI/4+p;diamond({x:a.x+Math.cos(ang)*48,y:a.y+Math.sin(ang)*48},5);}
      line(a.x,a.y,b.x,b.y,3);box(b.x-wave,b.y-wave,wave*2,wave*2,2);
    } else if(key==="enemy-horror") {
      for(const t of tiles){box(t.x-12*p,t.y-12*p,24*p,24*p,3);line(t.x-8,t.y-4,t.x,t.y+7);line(t.x,t.y+7,t.x+9,t.y-6);}impact(b,20+p*35);
      for(let ring=0;ring<3;ring++)diamond(b,16+((p+ring/3)%1)*84);
      for(let i=0;i<10;i++){const ang=i*2.4;dot(b.x+Math.cos(ang)*wave,b.y+Math.sin(ang)*wave-p*18,6);}
    } else if(key==="enemy-executive") {
      for(const t of tiles){box(t.x-12,t.y-12,24,24,2);line(t.x-9,t.y-5,t.x+8,t.y-5);line(t.x-9,t.y+3,t.x+3,t.y+3);}diamond(b,24+p*20);
      for(let i=0;i<10;i++){const ang=i*Math.PI/5+p*1.5;const at={x:a.x+Math.cos(ang)*wave,y:a.y+Math.sin(ang)*wave};diamond(at,6);line(at.x,at.y,b.x,b.y,1);}
      box(b.x-44,b.y-44,88,88,3);
    } else if(key==="enemy-summon") {
      diamond(b,12+p*19);for(let i=0;i<6;i++)dot(b.x-15+i*6,b.y+12-p*40,4);line(a.x,a.y,b.x,b.y,1);
    } else if(key==="enemy-paparazzi") {
      impact(a,15);for(const t of tiles){line(a.x,a.y,t.x,t.y,2);impact(t,8+p*10);}
    } else if(key==="enemy-shade") {
      for(let i=0;i<5;i++)box(b.x-12+i*3,b.y-12-p*14+i*4,21-i*3,17-i*2,2);
    } else if(key==="enemy-rat") {
      line(a.x,a.y,b.x,b.y,2);for(let i=0;i<3;i++){line(b.x-10+i*7,b.y-8,b.x-7+i*7,b.y+5);line(b.x-7+i*7,b.y+5,b.x-3+i*7,b.y-8);}
    } else if(key==="enemy-ghoul") {
      for(const t of tiles){line(a.x,a.y-20,t.x,t.y,6);box(t.x-9,t.y-5,18,10,5);}impact(b,12+p*15);
    } else if(key==="enemy-slime") {
      for(let i=0;i<9;i++){const ang=i*2.4,r=8+p*23;dot(b.x+Math.cos(ang)*r,b.y+Math.sin(ang)*r,4+i%3);}box(b.x-12,b.y+10,24,3,2);
    } else if(key==="enemy-sentinel") {
      for(const t of tiles){line(a.x,a.y,t.x,t.y,4);diamond(t,12);}diamond(a,16+p*9);
    } else {for(const t of tiles) {line(t.x-13,t.y-13,t.x+13,t.y+13,4);line(t.x+13,t.y-13,t.x-13,t.y+13,4);}}
    // Labels persist even with reduced motion; no full-screen flashes or shakes.
    const label=event.label||key;
    ctx.font="bold 11px monospace";ctx.textAlign="center";
    const labelAt=enemy?b:a,w=Math.min(230,label.length*7+12),x=Math.max(w/2+2,Math.min(ctx.canvas.width-w/2-2,labelAt.x)),y=Math.max(18,labelAt.y-40);
    ctx.fillStyle="#09141eee";ctx.fillRect(Math.round(x-w/2),Math.round(y-13),w,18);
    ctx.fillStyle=col;ctx.fillText(label.toUpperCase(),x,y);
    ctx.restore();
  }
  root.FinalCutArt = { sprite, tile, prop, poster, colors, effect, effectKeys };
})(window);
