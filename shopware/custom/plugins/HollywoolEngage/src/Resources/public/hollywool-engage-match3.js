(function () {
    'use strict';
  var BOARD_PX = 480;
    var BOARD_PADDING = 1;
    var BOARD_GAP = 2;
    var CELL_SIZE = 58;
  var SWAP_MS = 90, RETRY_LIMIT = 3, MAX_MOVES = 500, HINT_DELAY_MS = 5000;
  var EXTRA_MOVES_GRANT = 5;
  var BOOSTER_TYPES = ['hammer', 'shuffle', 'extraMoves'];
  var REFUSAL_REASONS = ('originDenied,origin,notConfigured,limit,tooFast,expired,unknownSession,' +
    'alreadyAccepted,badJournal,badRequest,awardingOff,noEnergy,notEnoughCoins,energyFull').split(',');
  var KIND_BALL = [0, 0x904125, 0x6B7A4F, 0x3E5C76, 0xC49A3A, 0x6E3B5C, 0xD9CFC0];
  var KIND_STITCH = [0, 0xF3E7DC, 0xE9EFE0, 0xD9E4F0, 0xF7EBD2, 0xEDDFE9, 0x8A6F5C];
  var TILE_BG = 0x32221d, TILE_SELECTED_BG = 0x543728, TILE_BORDER = 0x654738;
  var TILE_SELECTED_BORDER = 0xc49a3a;
  var TILE_KEYS = ['', 'ruby_heart', 'olive_skein', 'cobalt_spool', 'brass_button', 'plum_star', 'terracotta_ball'];
  var SPECIAL_KEYS = ['', 'thread_glow', 'thread_glow', 'yarn_bomb', 'rainbow_skein'];
  var BOOSTER_KEYS = { hammer: 'crochet_hook', shuffle: 'shuffle_basket', extraMoves: 'gold_button' };
  var LINEN = 0xF8F8F6, GOLD = 0xC49A3A;
  var SHIFT_DIRS = { arrowleft: 'left', arrowright: 'right', arrowup: 'up', arrowdown: 'down' };
  function text(root, key) { return root.getAttribute('data-text-' + key) || ''; }
  function format1(tpl, a) { return tpl.replace('%d', String(a)); }
  function format3(tpl, a, b, c) {
    return tpl.replace('%d', String(a)).replace('%d', String(b)).replace('%d', String(c));
  }
  function reasonMessage(root, answer) { return window.HwEngageApi.reasonText(root, answer); }
  function drawTileArt(g, kind, px, isSelected) {
    g.clear();
    var half = px / 2, r = px * 0.31, lineWidth = Math.max(2, px * 0.05);
    g.roundRect(-half, -half, px, px, px * 0.14);
    g.fill(isSelected ? TILE_SELECTED_BG : TILE_BG);
    var fillColor = KIND_BALL[kind] || KIND_BALL[1];
    g.circle(0, 0, r);
    g.fill(fillColor);
    var stitch = KIND_STITCH[kind] || KIND_STITCH[1];
    if (kind === 1 || kind === 2) {
      for (var i = -1; i <= 1; i++) {
        var across = i * r * 0.42;
        if (kind === 1) { g.moveTo(-r * 0.62, across); g.lineTo(r * 0.62, across); }
        else { g.moveTo(across, -r * 0.62); g.lineTo(across, r * 0.62); }
      }
      g.stroke({ width: lineWidth, color: stitch });
    } else if (kind === 3) {
      g.moveTo(-r * 0.58, r * 0.58); g.lineTo(r * 0.58, -r * 0.58);
      g.moveTo(-r * 0.58, r * 0.18); g.lineTo(r * 0.18, -r * 0.58);
      g.stroke({ width: lineWidth, color: stitch });
    } else if (kind === 4) {
      g.star(0, 0, 5, r * 0.55, r * 0.24);
      g.fill(stitch);
    } else if (kind === 5) {
      g.moveTo(-r * 0.5, -r * 0.5); g.lineTo(r * 0.5, r * 0.5);
      g.moveTo(r * 0.5, -r * 0.5); g.lineTo(-r * 0.5, r * 0.5);
      g.stroke({ width: lineWidth, color: stitch });
    } else {
      g.roundRect(-r * 0.42, -r * 0.42, r * 0.84, r * 0.84, px * 0.05);
      g.stroke({ width: lineWidth, color: stitch });
    }
  }
  function init(root) {
    function el(key) {
      return root.querySelector('[data-hw-engage-match3-' + key + ']');
    }
    var startUrl = root.getAttribute('data-start'), finishUrl = root.getAttribute('data-finish');
    var boardEl = el('board'), panEl = el('pan'), gainEl = el('gain'), timeEl = el('time');
    var timeFillEl = el('time-fill'), playBtn = el('play'), levelEl = el('level'), announceEl = el('announce');
    var movesEl = el('moves'), targetEl = el('target'), muteBtn = el('mute'), pauseBtn = el('pause');
    var title = el('title'), intro = el('intro'), portrait = el('portrait'), reward = el('reward');
    var calmPortrait = portrait && portrait.getAttribute('src');
    var overlay = el('overlay'), gamePanel = el('game'), pose = 'sheep_calm';
    var resultEl = el('result'), retryBtn = el('retry'), againBtn = el('again');
    var boosterEls = {};
    BOOSTER_TYPES.forEach(function (type) {
      boosterEls[type] = root.querySelector('[data-hw-engage-match3-booster="' + type + '"]');
    });
    if (!startUrl || !finishUrl || !boardEl || !timeEl || !playBtn || !resultEl || !againBtn) {
      return;
    }
    if (!window.HwGameShell || !window.HwMatch3 || !window.HwEngageApi || !window.PIXI) {
      resultEl.textContent = text(root, 'error');
      return;
    }
    var shell = window.HwGameShell;
    var HwMatch3 = window.HwMatch3;
    var PIXI = window.PIXI;
    var gsap = window.gsap || null;
    var audio = shell.createAudioManager({});
    var juice = shell.createJuiceFX({ gsap: gsap });
    var skin = null;
    var skinReady = shell.createAssetSkinLoader({ PIXI: PIXI })
      .load('match3', root.getAttribute('data-skin-manifest'))
      .then(function (loaded) {
        skin = loaded;
        showPortrait(pose);
        setImage(el('goal-art'), 'gold_button');
        BOOSTER_TYPES.forEach(function (type) {
          var button = boosterEls[type];
          if (!button || !skin.textures[BOOSTER_KEYS[type]]) { return; }
          var image = document.createElement('img');
          image.alt = '';
          setImage(image, BOOSTER_KEYS[type]);
          button.prepend(image);
        });
      });
    var stage = shell.createStageHost(boardEl, { PIXI: PIXI, width: BOARD_PX, height: BOARD_PX });
    var app = null, canvas = null, layer = null, hintRing = null, tiles = [], lastScreenW = 0;
    var size = 8, cells = size * size, cellSize = CELL_SIZE, kinds = 6;
    var board = [], specials = [], engineState = 0, isV2 = false, levelId = 1;
    var movesAllowed = 0, movesUsed = 0, units = 0, targetUnits = 0, selected = -1, cursor = 0;
    var boostersLeft = { hammer: 0, shuffle: 0, extraMoves: 0 };
    var focused = false, animating = false, queuedMove = null, armedBooster = null;
    var hintPair = null, playing = false, paused = false, pausedAt = 0, pendingAfterMove = false, finished = false, finishing = false, seq = 0;
    var token = '', minSeconds = 0, timerId = 0, startAt = 0, lastMoveMs = 0, lastInputAt = 0;
    var journal = [], retries = 0, starting = false, animation;
    var durationMs = Number(root.getAttribute('data-duration')) || 60000;
    var synthCtx = null;
    function playCue(name) {
      if (audio.isMuted()) { return; }
      audio.play(name);
      var Ctx = typeof window !== 'undefined' && (window.AudioContext || window.webkitAudioContext);
      if (!Ctx) { return; }
      try {
        if (!synthCtx) { synthCtx = new Ctx(); }
        if (synthCtx.state === 'suspended' && synthCtx.resume) { synthCtx.resume(); }
        var osc = synthCtx.createOscillator();
        var gain = synthCtx.createGain();
        var freqs = { swap: 330, invalid: 185, match: 523, special: 659, booster: 587, finish: 784 };
        var f = freqs[name] || 440;
        var now = synthCtx.currentTime;
        osc.type = name === 'invalid' ? 'triangle' : 'sine';
        osc.frequency.setValueAtTime(f, now);
        gain.gain.setValueAtTime(0.06, now);
        gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.14);
        osc.connect(gain);
        gain.connect(synthCtx.destination);
        osc.start(now);
        osc.stop(now + 0.15);
      } catch (e) {
      }
    }
    function syncPanControl() {
      if (!panEl || !boardEl) { return; }
      var maxScroll = Math.max(0, (boardEl.scrollWidth || 0) - (boardEl.clientWidth || 0));
      panEl.hidden = maxScroll <= 0;
      if (maxScroll > 0) {
        panEl.value = String(Math.round((boardEl.scrollLeft / maxScroll) * 100));
      }
    }
    function syncLayerScale() {
      if (!app || !layer) { return; }
      var screenW = (app.screen && app.screen.width) || (app.renderer && app.renderer.width) || BOARD_PX;
      var scale = screenW > 0 ? screenW / BOARD_PX : 1;
      lastScreenW = screenW;
      if (layer.scale && typeof layer.scale.set === 'function') {
        layer.scale.set(scale, scale);
      }
      syncPanControl();
    }
    function destroyTiles() {
      for (var d = 0; d < tiles.length; d++) {
        if (tiles[d] && tiles[d].node) {
          if (tiles[d].node.parent && typeof tiles[d].node.parent.removeChild === 'function') {
            tiles[d].node.parent.removeChild(tiles[d].node);
          }
          tiles[d].node.destroy({ children: true });
        }
      }
      tiles = [];
    }
    function togglePause() {
      if (!playing || finished) { return; }
      if (!paused) {
        paused = true;
        if (animation) { animation.pause(); }
        pausedAt = Date.now();
        clearHint();
        stage.pause();
      } else {
        var delta = Math.max(0, Date.now() - pausedAt);
        paused = false;
        pausedAt = 0;
        startAt += delta;
        lastInputAt += delta;
        stage.resume();
        if (animation) { animation.resume(); }
        updateHud();
        if (pendingAfterMove) {
          pendingAfterMove = false;
          afterMove();
        }
      }
      if (pauseBtn) {
        pauseBtn.setAttribute('aria-label', text(root, paused ? 'resume' : 'pause'));
        pauseBtn.setAttribute('data-active', String(paused));
        pauseBtn.setAttribute('aria-pressed', String(paused));
      }
    }
    function setImage(image, key) {
      if (!image) { return; }
      var url = skin && skin.textures[key];
      image.hidden = !url;
      if (url) { image.src = url; }
    }
    function showPortrait(key) {
      pose = key;
      window.HwEngageApi.setPortrait(portrait, key === 'sheep_calm' ? calmPortrait : skin && skin.textures[key]);
    }
    function showScreen(screen, heading, key) {
      var active = screen === 'play';
      root.setAttribute('data-match3-screen', screen);
      if (gamePanel) { gamePanel.hidden = !active; }
      if (overlay) { overlay.hidden = active; }
      if (intro) { intro.hidden = screen !== 'start'; }
      if (title) { title.textContent = text(root, heading); }
      if (reward) { reward.textContent = ''; }
      showPortrait(key || 'sheep_calm');
      if (levelEl) { levelEl.hidden = screen === 'checking'; }
    }
    function showResult(message) { resultEl.textContent = message; }
    function announceCell(index, isSelected) {
      if (!announceEl || index < 0 || index >= cells || board.length !== cells) { return; }
      var row = Math.floor(index / size) + 1;
      var col = (index % size) + 1;
      var tileName = text(root, 'tile' + String(board[index])) || String(board[index]);
      var tpl = text(root, isSelected ? 'cell-selected' : 'cell-status');
      if (!tpl) { return; }
            announceEl.textContent = tpl
                .replace('%d', String(row))
                .replace('%d', String(col))
                .replace('%s', tileName);
    }
    function neighborOf(index, dir) {
      var row = Math.floor(index / size), col = index % size;
      if (dir === 'left' && col > 0) { return index - 1; }
      if (dir === 'right' && col + 1 < size) { return index + 1; }
      if (dir === 'up' && row > 0) { return index - size; }
      if (dir === 'down' && row + 1 < size) { return index + size; }
      return -1;
    }
    function updateMuteButton() {
      if (muteBtn) {
        var muted = audio.isMuted();
        muteBtn.setAttribute('data-active', muted ? 'true' : 'false');
        muteBtn.setAttribute('aria-pressed', muted ? 'true' : 'false');
        muteBtn.setAttribute('aria-label', text(root, muted ? 'sound-unmute' : 'sound-mute'));
      }
    }
    function updateBoosterButtons() {
      BOOSTER_TYPES.forEach(function (type) {
        var btn = boosterEls[type];
        if (btn) {
          btn.disabled = !isV2 || !playing || finished || (boostersLeft[type] || 0) <= 0;
          btn.setAttribute('aria-pressed', armedBooster === type ? 'true' : 'false');
          btn.hidden = !isV2;
        }
      });
    }
    function updateScore() {
      if (!targetEl) { return; }
      targetEl.textContent = targetUnits > 0
        ? format1(format1(text(root, 'progress'), Math.min(units, targetUnits)), targetUnits)
        : format1(text(root, 'score'), units);
    }
    function updateHud() {
      var leftMs = playing ? Math.max(0, durationMs - Math.max(0, Date.now() - startAt)) : 0;
      timeEl.textContent = format1(text(root, 'hud-time'), Math.ceil(leftMs / 1000));
      if (timeFillEl) {
        var pct = durationMs > 0 ? Math.max(0, Math.min(100, (leftMs / durationMs) * 100)) : 0;
        timeFillEl.style.width = String(pct) + '%';
      }
      if (isV2) {
        if (movesEl) { movesEl.textContent = format1(text(root, 'moves-left'), Math.max(0, movesAllowed - movesUsed)); }
      }
      updateBoosterButtons();
    }
    function cellCenter(index) {
      var step = cellSize + BOARD_GAP;
      return {
        x: BOARD_PADDING + (index % size) * step + cellSize / 2,
        y: BOARD_PADDING + Math.floor(index / size) * step + cellSize / 2
      };
    }
    function cellFromPoint(canvas, pt) {
            var rect = canvas.getBoundingClientRect();
            if (!rect.width || !rect.height) {
                return -1;
            }
            var scaleX = BOARD_PX / rect.width;
            var scaleY = BOARD_PX / rect.height;
            var relX = (pt.x - rect.left) * scaleX - BOARD_PADDING;
            var relY = (pt.y - rect.top) * scaleY - BOARD_PADDING;
      if (relX < 0 || relY < 0) {
        return -1;
      }
      var step = cellSize + BOARD_GAP;
      var col = Math.floor(relX / step);
      var row = Math.floor(relY / step);
      if (col >= size || row >= size || relX - col * step > cellSize || relY - row * step > cellSize) {
        return -1;
      }
      return row * size + col;
    }
    function drawTileMarks(g, index) {
      g.clear();
      var px = cellSize, half = px / 2;
      var isSelected = index === selected;
      var isFocused = focused && playing && index === cursor;
      g.roundRect(-half + 1, -half + 1, px - 2, px - 2, px * 0.14);
      g.stroke({ width: isSelected ? 3 : 1, color: isSelected ? TILE_SELECTED_BORDER : TILE_BORDER });
      if (isFocused) {
        g.roundRect(-half + 3, -half + 3, px - 6, px - 6, px * 0.12);
        g.stroke({ width: 7, color: 0x120c09 });
        g.roundRect(-half + 3, -half + 3, px - 6, px - 6, px * 0.12);
        g.stroke({ width: 3, color: 0xfff3e1 });
      }
      if (tiles[index].badge) { return; }
      var special = specials[index] || 0;
      if (special === 1 || special === 2) {
        if (special === 1) { g.moveTo(-half + 3, 0); g.lineTo(half - 3, 0); }
        else { g.moveTo(0, -half + 3); g.lineTo(0, half - 3); }
        g.stroke({ width: Math.max(3, px * 0.1), color: LINEN });
      } else if (special === 3) {
        g.circle(0, 0, px * 0.31 + 3);
        g.stroke({ width: 2, color: GOLD });
      } else if (special === 4) {
        g.star(0, 0, 4, px * 0.22, px * 0.08);
        g.fill(GOLD);
      }
    }
    function tileSprite(tile, url, portion) {
      var sprite = new PIXI.Sprite(PIXI.Texture.from(url));
      sprite.anchor.set(0.5);
      sprite.scale.set(cellSize * portion / Math.max(sprite.texture.width, sprite.texture.height));
      tile.node.addChildAt(sprite, tile.node.children.indexOf(tile.marks));
      return sprite;
    }
    function drawTile(index) {
      var tile = tiles[index];
      if (!tile || index >= board.length) { return; }
      var kind = board[index];
      var key = TILE_KEYS[kind];
      var special = specials[index] || 0;
      var url = skin && skin.textures[key];
      var badgeUrl = skin && skin.textures[SPECIAL_KEYS[special]];
      if (tile.skinKey !== url) {
        if (tile.sprite) { tile.sprite.destroy(); }
        tile.skinKey = url;
        tile.sprite = url ? tileSprite(tile, url, 0.84) : null;
      }
      if (tile.special !== special || tile.badgeUrl !== badgeUrl) {
        if (tile.badge) { tile.badge.destroy(); }
        tile.special = special;
        tile.badgeUrl = badgeUrl;
        tile.badge = badgeUrl ? tileSprite(tile, badgeUrl, 0.44) : null;
        if (tile.badge) {
          tile.badge.position.set(cellSize * 0.22, -cellSize * 0.22);
          if (special === 2) { tile.badge.rotation = Math.PI / 2; }
        }
      }
      if (tile.sprite) {
        var half = cellSize / 2;
        tile.art.clear();
        tile.art.roundRect(-half, -half, cellSize, cellSize, cellSize * 0.14);
        tile.art.fill(index === selected ? TILE_SELECTED_BG : TILE_BG);
      } else {
        drawTileArt(tile.art, kind, cellSize, index === selected);
      }
      drawTileMarks(tile.marks, index);
    }
    function renderBoard() {
      if (!layer || board.length !== cells) {
        return;
      }
      syncLayerScale();
      if (tiles.length !== cells) {
        destroyTiles();
        for (var j = 0; j < cells; j++) {
          var node = new PIXI.Container();
          var art = new PIXI.Graphics();
          var marks = new PIXI.Graphics();
          node.addChild(art);
          node.addChild(marks);
          layer.addChild(node);
          tiles.push({ node: node, art: art, marks: marks, sprite: null, skinKey: null });
        }
        if (hintRing) { layer.addChild(hintRing); }
      }
      for (var i = 0; i < cells; i++) {
        var tile = tiles[i];
        if (tile) {
          var pos = cellCenter(i);
          tile.node.x = pos.x;
          tile.node.y = pos.y;
          drawTile(i);
        }
      }
    }
    function redrawTile(index) {
      if (index >= 0 && index < cells && tiles[index] && board.length === cells) { drawTile(index); }
    }
    function clearTimer() { if (timerId) { window.clearInterval(timerId); timerId = 0; } }
    function clearHint() { hintPair = null; if (hintRing) { hintRing.clear(); } }
    function maybeShowHint() {
      if (!playing || finished || animating || hintPair || board.length !== cells
        || Date.now() - lastInputAt < HINT_DELAY_MS) { return; }
      hintPair = HwMatch3.findHintV2(board, specials, size, kinds);
      if (hintPair && hintRing) {
        hintRing.clear();
        for (var i = 0; i < hintPair.length; i++) {
          var pos = cellCenter(hintPair[i]);
          hintRing.circle(pos.x, pos.y, cellSize * 0.46);
        }
        hintRing.stroke({ width: 3, color: GOLD });
        hintRing.alpha = shell.reducedMotion() ? 0.6 : 0.55;
      }
    }
    function showSavedResult(data) {
      var stats = data.stats;
      var hasGoal = stats && targetUnits > 0;
      var won = hasGoal && (isV2 ? stats.stars >= 1 : stats.units >= targetUnits);
      showScreen('result', hasGoal ? (won ? 'won' : 'lost') : 'title',
        hasGoal ? (won ? 'sheep_victory' : 'sheep_sleepy') : 'sheep_calm');
      if (stats) {
        showResult(isV2 ? format1(text(root, 'result-stars'), stats.stars)
          : format3(text(root, 'result'), stats.units, stats.cascades, stats.valid));
      } else {
        showResult(reasonMessage(root, data));
      }
      if (reward) {
        var points = Number.isInteger(data.points)
          ? (data.points > 0 ? format1(text(root, 'result-points'), data.points) : text(root, 'result-zero'))
          : '';
        reward.textContent = window.HwEngageApi.rewardText(root, data, points);
      }
      if (title) { title.focus({ preventScroll: true }); }
    }
    function showFinishError() {
      finishing = false;
      showScreen('result', 'title');
      showResult(text(root, 'error'));
      if (retryBtn) { retryBtn.hidden = false; retryBtn.disabled = false; }
      againBtn.hidden = false;
      againBtn.disabled = false;
    }
    function showChecking() {
      showScreen('checking', 'checking');
      showResult('');
      if (title) { title.focus({ preventScroll: true }); }
    }
    function sendFinish() {
      var activeSeq = seq;
      var activeToken = token;
      finishing = true;
      againBtn.disabled = true;
      showChecking();
      if (retryBtn) { retryBtn.hidden = true; retryBtn.disabled = true; }
      window.HwEngageApi.finish(root, activeToken, journal).then(function (answer) {
        if (activeSeq !== seq || activeToken !== token) { return; }
        var status = answer && typeof answer.status === 'number' ? answer.status : 0;
        var data = answer && answer.body;
        var okStatus = status >= 200 && status < 500;
        if (!okStatus || !data || typeof data !== 'object' || typeof data.ok !== 'boolean') {
          showFinishError();
          return;
        }
        if (data.ok === true) {
          if (status > 299) { showFinishError(); return; }
          finishing = false;
          showSavedResult(data);
          againBtn.hidden = false;
          againBtn.disabled = false;
          return;
        }
        if (REFUSAL_REASONS.indexOf(data.reason) === -1) {
          showFinishError();
          return;
        }
        if (data.reason === 'alreadyAccepted') {
          finishing = false; showSavedResult(data); againBtn.hidden = false; againBtn.disabled = false;
          return;
        }
        if (data.reason === 'tooFast' && retries < RETRY_LIMIT) {
          retries += 1;
          var waitMs = Math.max(500, minSeconds * 1000 - (Date.now() - startAt) + 250);
          showResult(reasonMessage(root, data));
          window.setTimeout(sendFinish, waitMs);
          return;
        }
        finishing = false;
        showScreen('result', 'title');
        showResult(reasonMessage(root, data));
        againBtn.hidden = false;
        againBtn.disabled = false;
      }).catch(function () {
        if (activeSeq !== seq || activeToken !== token) { return; }
        showFinishError();
      });
    }
    function finishGame() {
      if (finished) {
        return;
      }
      playing = false;
      if (animation) { animation.kill(); animation = null; }
      showChecking();
      paused = false;
      pausedAt = 0;
      pendingAfterMove = false;
      finished = true;
      queuedMove = null;
      stage.resume();
      clearTimer();
      clearHint();
      if (levelEl) { levelEl.disabled = false; }
      playCue('finish');
      var prev = selected;
      selected = -1;
      armedBooster = null;
      redrawTile(prev);
      updateHud();
      var waitMs = Math.max(0, minSeconds * 1000 - (Date.now() - startAt));
      if (waitMs > 0) { window.setTimeout(sendFinish, waitMs); } else { sendFinish(); }
    }
    function animateSwap(a, b, reverse, done) {
      if (shell.reducedMotion() || !gsap || !tiles[a] || !tiles[b]) { done(); return; }
      var posA = cellCenter(a), posB = cellCenter(b);
      animating = true;
      animation = gsap.timeline({
        repeat: reverse ? 1 : 0, yoyo: reverse,
        onComplete: function () { animation = null; animating = false; done(); }
      });
      animation.to(tiles[a].node, { x: posB.x, y: posB.y, duration: SWAP_MS / 1000 }, 0)
        .to(tiles[b].node, { x: posA.x, y: posA.y, duration: SWAP_MS / 1000 }, 0);
    }
    function animateClear(gone, done) {
      if (!gone || shell.reducedMotion() || !gsap || tiles.length !== cells) { done(); return; }
      var removed = tiles.filter(function (tile, index) { return gone[index]; });
      animating = true;
      animation = gsap.timeline({onComplete: function () {
        removed.forEach(function (tile) { tile.node.alpha = 1; });
        renderBoard();
        animation = gsap.timeline({onComplete: function () {
          animation = null;
          animating = false;
          done();
        }});
        for (var col = 0; col < size; col++) {
          var gaps = 0;
          for (var row = size - 1; row >= 0; row--) {
            var index = row * size + col;
            var node = tiles[index].node;
            if (gone[index]) { gaps++; }
            if (gaps) {
              var y = node.y;
              node.y -= gaps * (cellSize + BOARD_GAP);
              node.alpha = 0.7;
              animation.to(node, { y: y, alpha: 1, duration: 0.16, ease: 'power2.in' }, 0);
            }
          }
        }
      }});
      animation.to(removed.map(function (tile) { return tile.node; }), { alpha: 0.18, duration: 0.1 });
    }
    function trySwap(a, b) {
      if (!playing || finished || paused) { return; }
      if (journal.length >= MAX_MOVES || (isV2 && movesUsed >= movesAllowed)) { return; }
      if (animating) {
        if (!queuedMove) { queuedMove = [a, b]; }
        return;
      }
      doSwap(a, b);
    }
    function doSwap(a, b) {
      if (!playing || finished || paused) { return; }
      if (journal.length >= MAX_MOVES || (isV2 && movesUsed >= movesAllowed)) { return; }
      var elapsed = Date.now() - startAt;
      if (elapsed >= durationMs) { finishGame(); return; }
      var t = Math.min(durationMs, Math.max(lastMoveMs, elapsed));
      var gone;
      function capture(cleared) { if (!gone) { gone = cleared; } }
      var played = isV2
        ? HwMatch3.playV2(board, specials, engineState, size, kinds, a, b, capture)
        : HwMatch3.play(board, engineState, a, b, capture);
      if (played === null) {
        playCue('invalid');
        juice.nudge(boardEl, 4, 160);
        animateSwap(a, b, true, function () {
          renderBoard();
          announceCell(cursor, false);
        });
        return;
      }
      playCue(played.cascades > 1 ? 'special' : 'match');
      lastMoveMs = t;
      journal.push([a, b, t]);
      board = played.board;
      engineState = played.state;
      if (isV2) { specials = played.specials; }
      movesUsed += 1;
      units += played.units;
      updateScore();
      updateHud();
      animateSwap(a, b, false, function () {
        var swapTile = tiles[a];
        if (swapTile && tiles[b]) {
          tiles[a] = tiles[b];
          tiles[b] = swapTile;
        }
        if (gainEl) { gainEl.textContent = text(root, 'matched'); }
        animateClear(gone, afterMove);
      });
    }
    function afterMove() {
      if (paused) {
        pendingAfterMove = true;
        return;
      }
      renderBoard();
      if (playing && (journal.length >= MAX_MOVES || (isV2 && movesUsed >= movesAllowed))) {
        queuedMove = null;
        finishGame();
        return;
      }
      if (queuedMove && playing && !finished && !paused) {
        var q = queuedMove;
        queuedMove = null;
        trySwap(q[0], q[1]);
        return;
      }
      queuedMove = null;
    }
    function applyBooster(type, cell) {
      if (!isV2 || !playing || finished || paused || animating || (boostersLeft[type] || 0) <= 0) { return; }
      var elapsed = Date.now() - startAt;
      if (elapsed >= durationMs) { finishGame(); return; }
      var t = Math.min(durationMs, Math.max(lastMoveMs, elapsed));
      playCue('booster');
      if (type === 'extraMoves') {
        lastMoveMs = t;
        boostersLeft.extraMoves -= 1;
        movesAllowed += EXTRA_MOVES_GRANT;
        journal.push([-3, 0, t]);
        updateHud();
        announceBooster('extraMoves');
        return;
      }
      if (type === 'hammer' && (cell < 0 || cell >= cells)) { return; }
      var gone;
      var applied = HwMatch3.applyBoosterV2(board, specials, engineState, size, kinds, type, cell,
        function (cleared) { if (!gone) { gone = cleared; } });
      if (applied === null) {
        return;
      }
      lastMoveMs = t;
      boostersLeft[type] -= 1;
      journal.push([type === 'hammer' ? -1 : -2, type === 'hammer' ? cell : 0, t]);
      board = applied.board;
      specials = applied.specials;
      engineState = applied.state;
      units += applied.units;
      updateScore();
      updateHud();
      announceBooster(type);
      if (type === 'shuffle' && !shell.reducedMotion()) { juice.nudge(boardEl, 4, 200); }
      animateClear(gone, afterMove);
    }
    function announceBooster(type) {
      if (gainEl) {
        var keys = { hammer: 'booster-hammer', shuffle: 'booster-shuffle', extraMoves: 'booster-extra-moves' };
        gainEl.textContent = text(root, keys[type]);
      }
    }
    function pickCell(index) {
      if (!playing || finished || paused || index < 0 || index >= cells) { return; }
      lastInputAt = Date.now();
      clearHint();
      var prevCursor = cursor;
      cursor = index;
      redrawTile(prevCursor);
      redrawTile(cursor);
      if (Date.now() - startAt >= durationMs) {
        finishGame();
        return;
      }
      if (armedBooster === 'hammer') {
        armedBooster = null;
        updateBoosterButtons();
        applyBooster('hammer', index);
        return;
      }
      if (selected === -1) {
        selected = index;
        redrawTile(selected);
        announceCell(selected, true);
        return;
      }
      if (selected === index) {
        selected = -1;
        redrawTile(index);
        announceCell(index, false);
        return;
      }
      var rowA = Math.floor(selected / size);
      var colA = selected % size;
      var rowB = Math.floor(index / size);
      var colB = index % size;
      if (Math.abs(rowA - rowB) + Math.abs(colA - colB) !== 1) {
        var old = selected;
        selected = index;
        redrawTile(old);
        redrawTile(index);
        announceCell(index, true);
        return;
      }
      var a = selected, b = index;
      selected = -1;
      redrawTile(a);
      trySwap(a, b);
    }
    function swipeSwap(dir, startPoint) {
      if (!playing || finished || paused || !canvas) { return; }
      var index = cellFromPoint(canvas, startPoint);
      var target = index < 0 ? -1 : neighborOf(index, dir);
      if (target < 0) { return; }
      lastInputAt = Date.now();
      clearHint();
      var prevCursor = cursor;
      cursor = index;
      redrawTile(prevCursor);
      redrawTile(cursor);
      selected = -1;
      trySwap(index, target);
    }
    function startDeal(data) {
      var deal = data.deal || {};
      var seed = Number(deal.seed) || 0;
      if (seed < 1) {
        showResult(text(root, 'error'));
        playBtn.disabled = false;
        playBtn.hidden = false;
        return;
      }
      isV2 = deal.rulesVersion === 2;
      if (isV2) {
        levelId = Math.max(1, Math.min(HwMatch3.LEVEL_COUNT, Number(deal.levelId) || 1));
        var generated = HwMatch3.generateV2(seed, levelId);
        board = generated.board;
        specials = generated.specials;
        engineState = generated.state;
        size = generated.size;
        kinds = generated.kinds;
        movesAllowed = Math.max(0, Number(deal.movesLimit) || 0);
        targetUnits = Math.max(0, Number(deal.targetUnits) || 0);
        boostersLeft = { hammer: 0, shuffle: 0, extraMoves: 0 };
        BOOSTER_TYPES.forEach(function (type) {
          boostersLeft[type] = Math.max(0, Number((deal.boosters || {})[type]) || 0);
        });
      } else {
        var gen1 = HwMatch3.generate(seed);
        board = gen1.board;
        specials = [];
        for (var z = 0; z < board.length; z++) { specials[z] = 0; }
        engineState = gen1.state;
        size = HwMatch3.SIZE;
        kinds = HwMatch3.KINDS;
        movesAllowed = targetUnits = 0;
        boostersLeft = { hammer: 0, shuffle: 0, extraMoves: 0 };
      }
      cells = size * size;
      cellSize = size < 8
        ? (BOARD_PX - 2 * BOARD_PADDING - (size - 1) * BOARD_GAP) / size
        : CELL_SIZE;
      boardEl.style.setProperty('--match3-board-min', Math.ceil(40 * BOARD_PX / cellSize) + 'px');
      token = String(data.token || '');
      durationMs = Number(deal.durationMs) || Number(root.getAttribute('data-duration')) || 60000;
      root.setAttribute('data-duration', String(durationMs));
      minSeconds = Number(data.minSeconds) || 0;
      startAt = Date.now();
      lastMoveMs = 0;
      lastInputAt = startAt;
      journal = [];
      movesUsed = retries = units = 0;
      selected = -1;
      cursor = 0;
      armedBooster = queuedMove = null;
      boardEl.scrollLeft = 0;
      animating = finished = finishing = paused = pendingAfterMove = false;
      pausedAt = 0;
      stage.resume();
      seq += 1;
      playing = true;
      if (gainEl) { gainEl.textContent = ''; }
      showScreen('play', 'title');
      updateScore();
      if (pauseBtn) {
        pauseBtn.setAttribute('aria-label', text(root, 'pause'));
        pauseBtn.setAttribute('data-active', 'false');
        pauseBtn.setAttribute('aria-pressed', 'false');
      }
      if (document.hidden) { togglePause(); }
      showResult('');
      playBtn.hidden = true;
      againBtn.hidden = true;
      againBtn.disabled = true;
      if (retryBtn) { retryBtn.hidden = true; retryBtn.disabled = true; }
      clearHint();
      destroyTiles();
      renderBoard();
      updateHud();
      if (gamePanel && canvas) {
        canvas.focus({ preventScroll: true });
        window.HwEngageApi.showPlayingStage(root);
      }
      clearTimer();
      timerId = window.setInterval(function () {
        if (!playing) { clearTimer(); return; }
        if (paused) { return; }
        if (Date.now() - startAt >= durationMs) { finishGame(); return; }
        updateHud();
        maybeShowHint();
      }, 100);
    }
    async function requestStart() {
      if (starting || finishing || playing) { return; }
      starting = true;
      showScreen('start', 'title');
      showResult(text(root, 'loading'));
      playBtn.hidden = false;
      playBtn.disabled = true;
      againBtn.hidden = true;
      if (retryBtn) { retryBtn.hidden = true; }
      audio.unlock();
      var level = levelEl && levelEl.querySelector('input:checked');
      try {
        var ready = await Promise.all([stageReady, skinReady]);
        if (ready[0] === false || !app) { throw new Error('stage unavailable'); }
        var answer = await window.HwEngageApi.start(root, { level: level ? level.value : '1' });
        var data = answer && answer.body;
        if (!data || data.ok !== true) { showResult(reasonMessage(root, data)); return; }
        startDeal(data);
      } catch (error) {
        showResult(text(root, 'error'));
      } finally {
        starting = false;
        playBtn.disabled = false;
        if (!playing && gamePanel) { playBtn.focus({ preventScroll: true }); }
      }
    }
    function scrollCellIntoView(index) {
      if (!boardEl || !canvas || boardEl.scrollWidth <= boardEl.clientWidth) {
        return;
      }
      var rect = canvas.getBoundingClientRect();
      var scale = (rect.width || canvas.clientWidth) / BOARD_PX;
      if (!scale) {
        return;
      }
      var step = cellSize + BOARD_GAP;
      var cellLeft = (BOARD_PADDING + (index % size) * step) * scale;
      var cellRight = cellLeft + cellSize * scale;
      var viewLeft = boardEl.scrollLeft;
      var viewRight = viewLeft + boardEl.clientWidth;
      if (cellRight > viewRight) {
        boardEl.scrollLeft = Math.ceil(cellRight - boardEl.clientWidth);
      } else if (cellLeft < viewLeft) {
        boardEl.scrollLeft = Math.floor(cellLeft);
      }
    }
    function moveCursor(nextIndex) {
      if (nextIndex === cursor || nextIndex < 0 || nextIndex >= cells) { return; }
      var prev = cursor;
      cursor = nextIndex;
      redrawTile(prev);
      redrawTile(cursor);
            scrollCellIntoView(cursor);
            announceCell(cursor, selected === cursor);
    }
    function handleBoardKey(name) {
      if (!playing || finished) { return; }
      if (name === 'escape') { togglePause(); return; }
      if (paused) { return; }
      if (name === 'enter' || name === 'space') { pickCell(cursor); return; }
      if (name === '1') {
        armedBooster = armedBooster === 'hammer' ? null : 'hammer';
        updateBoosterButtons();
        return;
      }
      if (name === '2' || name === '3') { applyBooster(name === '2' ? 'shuffle' : 'extraMoves', -1); return; }
      var next = neighborOf(cursor, name);
      if (next >= 0) { moveCursor(next); }
    }
    function handleShiftSwap(event) {
      if (!event.shiftKey || !playing || finished || paused) { return; }
      var target = neighborOf(cursor, SHIFT_DIRS[event.key.toLowerCase()]);
      if (target < 0) { return; }
      if (event.stopPropagation) { event.stopPropagation(); }
      if (event.preventDefault) { event.preventDefault(); }
      selected = -1;
      lastInputAt = Date.now();
      clearHint();
      trySwap(cursor, target);
    }
    function onBoosterClick(type) {
      if (!isV2 || !playing || finished || paused || animating || (boostersLeft[type] || 0) <= 0) { return; }
      if (type === 'hammer') {
        armedBooster = armedBooster === 'hammer' ? null : 'hammer';
        updateBoosterButtons();
        announceBooster('hammer');
        return;
      }
      applyBooster(type, -1);
    }
    function wireStage() {
      return stage.init().then(function () {
        app = stage.app;
        if (!app) { return; }
        canvas = app.canvas;
        canvas.setAttribute('tabindex', '0');
        canvas.setAttribute('role', 'grid');
        canvas.setAttribute('aria-label', boardEl.getAttribute('aria-label') || 'Match three');
        var pointerDownAt = 0;
        canvas.addEventListener('pointerdown', function () { pointerDownAt = Date.now(); });
        canvas.addEventListener('focus', function () {
          focused = true;
          redrawTile(cursor);
          if (Date.now() - pointerDownAt > 250) { scrollCellIntoView(cursor); }
          if (playing && !finished) { announceCell(cursor, selected === cursor); }
        });
        canvas.addEventListener('blur', function () { focused = false; redrawTile(cursor); });
        canvas.addEventListener('keydown', handleShiftSwap);
        layer = new PIXI.Container();
        app.stage.addChild(layer);
        syncLayerScale();
        hintRing = new PIXI.Graphics();
        layer.addChild(hintRing);
        if (typeof window !== 'undefined' && typeof window.ResizeObserver === 'function') {
          var scaleObserver = new window.ResizeObserver(function () { syncLayerScale(); });
          scaleObserver.observe(boardEl);
        }
        if (app.ticker) {
          app.ticker.add(function () {
            var curW = (app.screen && app.screen.width) || (app.renderer && app.renderer.width) || BOARD_PX;
            if (curW !== lastScreenW) { syncLayerScale(); }
            if (!shell.reducedMotion() && hintPair && hintRing) {
              hintRing.alpha = 0.45 + 0.3 * Math.sin(Date.now() / 280);
            }
          });
        }
        var keyNames = { enter: 'enter', ' ': 'space', escape: 'escape', a: 'left', d: 'right', w: 'up', s: 'down' };
        canvas.addEventListener('keydown', function (event) {
          var name = event.key.toLowerCase();
          if (!playing || event.shiftKey && SHIFT_DIRS[name]) { return; }
          var key = SHIFT_DIRS[name] || keyNames[name] || (/^[1-3]$/.test(name) ? name : '');
          if (!key) { return; }
          event.preventDefault();
          handleBoardKey(key);
        });
        var pointer;
        canvas.addEventListener('pointerdown', function (event) {
          if (!playing || paused || pointer || event.button !== 0) { return; }
          audio.unlock();
          pointer = { id: event.pointerId, x: event.clientX, y: event.clientY };
          canvas.setPointerCapture(event.pointerId);
        });
        canvas.addEventListener('pointerup', function (event) {
          if (!pointer || pointer.id !== event.pointerId) { return; }
          var origin = pointer;
          pointer = null;
          var dx = event.clientX - origin.x, dy = event.clientY - origin.y;
          if (Math.max(Math.abs(dx), Math.abs(dy)) < 18) { pickCell(cellFromPoint(canvas, origin)); }
          else { swipeSwap(Math.abs(dx) >= Math.abs(dy) ? (dx < 0 ? 'left' : 'right') : (dy < 0 ? 'up' : 'down'), origin); }
        });
        canvas.addEventListener('lostpointercapture', function () { pointer = null; });
        if (board.length === cells) { renderBoard(); }
      });
    }
    function refocusBoard(event) {
      if (event.detail > 0 && playing && canvas) { canvas.focus({ preventScroll: true }); }
    }
    if (pauseBtn) {
      pauseBtn.addEventListener('click', function (event) { togglePause(); refocusBoard(event); });
    }
    document.addEventListener('visibilitychange', function () {
      if (document.hidden && playing && !paused) { togglePause(); }
    });
    if (panEl && boardEl) {
      panEl.addEventListener('keydown', function (event) {
        if (event.stopPropagation) { event.stopPropagation(); }
      });
      panEl.addEventListener('input', function () {
        var maxScroll = Math.max(0, (boardEl.scrollWidth || 0) - (boardEl.clientWidth || 0));
        if (maxScroll > 0) {
          boardEl.scrollLeft = Math.round((Number(panEl.value) / 100) * maxScroll);
        }
      });
      boardEl.addEventListener('scroll', syncPanControl);
    }
    if (muteBtn) {
      muteBtn.addEventListener('click', function (event) { audio.toggleMute(); updateMuteButton(); refocusBoard(event); });
    }
    BOOSTER_TYPES.forEach(function (type) {
      if (boosterEls[type]) {
        boosterEls[type].addEventListener('click', function () { onBoosterClick(type); });
      }
    });
    updateMuteButton();
    updateBoosterButtons();
    var stageReady = wireStage().catch(function () {
      showResult(text(root, 'error'));
      playBtn.disabled = true;
      return false;
    });
    updateHud();
    playBtn.addEventListener('click', requestStart);
    againBtn.addEventListener('click', requestStart);
    if (retryBtn) {
      retryBtn.addEventListener('click', sendFinish);
    }
  }
  var roots = document.querySelectorAll('[data-hw-engage-game="match3"]');
  Array.prototype.forEach.call(roots, init);
})();
