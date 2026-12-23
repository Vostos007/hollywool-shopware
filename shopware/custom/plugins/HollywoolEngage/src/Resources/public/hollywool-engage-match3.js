(function () {
    'use strict';
  var BOARD_PX = 480;
    var BOARD_PADDING = 1;
    var BOARD_GAP = 2;
    var CELL_SIZE = 58;
  var RETRY_LIMIT = 3, MAX_MOVES = 500, HINT_DELAY_MS = 5000;
  var EXTRA_MOVES_GRANT = 5;
  var BOOSTER_TYPES = ['hammer', 'shuffle', 'extraMoves'];
  var REFUSAL_REASONS = ('originDenied,origin,notConfigured,limit,tooFast,expired,unknownSession,' +
    'alreadyAccepted,badJournal,badRequest,awardingOff,noEnergy,notEnoughCoins,energyFull').split(',');
  var TILE_BG = 0x32221d, TILE_SELECTED_BG = 0x543728, TILE_BORDER = 0x654738;
  var TILE_SELECTED_BORDER = 0xc49a3a;
  var TILE_KEYS = ['', 'ruby_heart', 'olive_skein', 'cobalt_spool', 'brass_button', 'plum_star', 'terracotta_ball'];
  var SPECIAL_KEYS = ['', 'thread_glow', 'thread_glow', 'yarn_bomb'];
  var BOOSTER_KEYS = { hammer: 'crochet_hook', shuffle: 'shuffle_basket', extraMoves: 'extra_moves' };
  var LINEN = 0xF8F8F6, GOLD = 0xC49A3A;
  var SHIFT_DIRS = { arrowleft: 'left', arrowright: 'right', arrowup: 'up', arrowdown: 'down' };
  function text(root, key) { return root.getAttribute('data-text-' + key) || ''; }
  var format1 = window.hwEngageFormatPoints || ((tpl, a) => tpl.replace('%d', String(a)));
  function format3(tpl, a, b, c) {
    return tpl.replace('%d', String(a)).replace('%d', String(b)).replace('%d', String(c));
  }
  function init(root) {
    var api = window.HwEngageApi;
    var el = key => root.querySelector('[data-hw-engage-match3-' + key + ']');
    var boardEl = el('board'), panEl = el('pan'), gainEl = el('gain'), timeEl = el('time');
    var playBtn = el('play'), levelEl = el('level'), announceEl = el('announce');
    var movesEl = el('moves'), targetEl = el('target'), muteBtn = el('mute'), pauseBtn = el('pause');
    var title = el('title'), intro = el('intro'), portrait = el('portrait'), reward = el('reward');
    var calmPortrait = portrait && portrait.getAttribute('src');
    var overlay = el('overlay'), gamePanel = el('game'), pose = 'sheep_calm';
    var resultEl = el('result'), retryBtn = el('retry'), againBtn = el('again');
    var boosterEls = {};
    BOOSTER_TYPES.forEach(function (type) {
      boosterEls[type] = root.querySelector('[data-hw-engage-match3-booster="' + type + '"]');
    });
    if (!boardEl || !timeEl || !playBtn || !resultEl || !againBtn ||
        !root.getAttribute('data-start') || !root.getAttribute('data-finish')) {
      return;
    }
    if (!window.HwGameShell || !window.HwMatch3 || !window.HwCountdown || !api) {
      resultEl.textContent = text(root, 'error');
      return;
    }
    var shell = window.HwGameShell;
    var HwMatch3 = window.HwMatch3;
    var PIXI, stage, stageReady, skinReady, warmSkin, fx;
    var audio = shell.createAudioManager({});
    var skin = null;
    var manifest = root.getAttribute('data-skin-manifest');
    var loadAssets = window.HwEngageGameAssets?.(playBtn, function () {
      warmSkin ??= shell.createAssetSkinLoader({}).load('match3', manifest);
    });

    async function prepareStage() {
      PIXI = window.PIXI;
      if (!PIXI || typeof window.HwMatch3FX?.drawTileArt !== 'function') {
        throw new Error('Match three renderer unavailable');
      }
      if (!skinReady) {
        var gsap = window.gsap;
        fx = gsap && window.HwMatch3FX && window.HwMatch3FX(root, gsap, shell, targetEl);
        skinReady = shell.createAssetSkinLoader({ PIXI: PIXI }).load('match3', manifest).then(function (loaded) {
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
      }
      if (!stageReady) {
        stage = shell.createStageHost(boardEl, { PIXI: PIXI, preference: 'canvas', width: BOARD_PX, height: BOARD_PX });
        stageReady = wireStage().catch(function (error) {
          stage.destroy();
          stageReady = null;
          throw error;
        });
      }
      return Promise.all([stageReady, skinReady]);
    }
    var app = null, canvas = null, layer = null, hintRing = null, tiles = [], lastScreenW = 0;
    var size = 8, cells = size * size, cellSize = CELL_SIZE, kinds = 6;
    var board = [], specials = [], engineState = 0, isV2 = false, levelId = 1;
    var movesAllowed = 0, movesUsed = 0, units = 0, targetUnits = 0, selected = -1, cursor = 0;
    var boostersLeft = { hammer: 0, shuffle: 0, extraMoves: 0 };
    var dirty = true, focused = false, animating = false, queuedMove = null, armedBooster = null;
    var hintPair = null, playing = false, paused = false, pausedAt = 0, pendingAfterMove = false, finished = false, finishing = false, seq = 0;
    var token = '', minSeconds = 0, timerId = 0, startAt = 0, lastMoveMs = 0, lastInputAt = 0;
    var offscreenPause = false;
    var journal = [], retries = 0, starting = false, animation;
    var durationMs = Number(root.getAttribute('data-duration')) || 60000;
    var synthCtx = null;
    function playCue(name, depth) {
      if (audio.isMuted()) { return; }
      audio.play(name);
      var Ctx = typeof window !== 'undefined' && (window.AudioContext || window.webkitAudioContext);
      if (!Ctx) { return; }
      try {
        if (!synthCtx) { synthCtx = new Ctx(); }
        if (synthCtx.state === 'suspended' && synthCtx.resume) { synthCtx.resume(); }
        var osc = synthCtx.createOscillator();
        var gain = synthCtx.createGain();
        var freqs = { invalid: 185, match: 523, booster: 587, finish: 784 };
        var rise = Math.min(depth || 0, 10);
        var f = (freqs[name] || 440) * Math.pow(2, rise / 12);
        var now = synthCtx.currentTime;
        osc.type = name === 'invalid' ? 'triangle' : 'sine';
        osc.frequency.setValueAtTime(f, now);
        gain.gain.setValueAtTime(0.06 + rise * 0.006, now);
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
      dirty = true;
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
      if (fx) { fx.clearCache(); }
    }
    var countdown = window.HwCountdown(el('time-fill'), updateTime, 100);

    function updateTime(leftMs) {
      var label = format1(text(root, 'hud-time'), Math.ceil(leftMs / 1000));
      if (timeEl.textContent !== label) { timeEl.textContent = label; }
    }

    function startCountdown() {
      countdown.start(durationMs, () => startAt + durationMs - (pausedAt || Date.now()));
    }

    function togglePause() {
      if (!playing || finished) { return; }
      if (!paused) {
        paused = true;
        if (animation) { animation.pause(); }
        pausedAt = Date.now();
        countdown.stop();
        clearTimer();
        clearHint();
        stage.pause();
        updateBoosterButtons();
      } else {
        var delta = Math.max(0, Date.now() - pausedAt);
        paused = false;
        pausedAt = 0;
        startAt += delta;
        lastInputAt += delta;
        startCountdown();
        startTimer();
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
      api.setPortrait(portrait, key === 'sheep_calm' ? calmPortrait : skin && skin.textures[key]);
    }
    var firstLevels = root.querySelector('[data-first-levels]');
    var moreLevels = root.querySelector('[data-levels]');
    var desktop = moreLevels && window.matchMedia('(min-width: 768px)');
    if (desktop) { moreLevels.open = desktop.matches; }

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
      if (moreLevels && screen === 'result') {
        moreLevels.firstElementChild.after(firstLevels);
        moreLevels.open = false;
      } else if (moreLevels && screen === 'start' && moreLevels.contains(firstLevels)) {
        moreLevels.before(firstLevels);
        moreLevels.open = desktop.matches;
      }
    }
    function showResult(message) { resultEl.textContent = message; }
    function announceCell(index, isSelected) {
      if (!announceEl || index < 0 || index >= cells || board.length !== cells) { return; }
      var row = Math.floor(index / size) + 1;
      var col = (index % size) + 1;
      var kind = board[index];
      var tileName = (skin?.textures[TILE_KEYS[kind]] && text(root, 'art-tile' + kind))
        || text(root, 'tile' + kind) || String(kind);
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
    function canUseBooster(type) {
      return isV2 && playing && !finished && !paused && !animating && (boostersLeft[type] || 0) > 0;
    }
    function updateBoosterButtons() {
      BOOSTER_TYPES.forEach(function (type) {
        var btn = boosterEls[type];
        if (btn) {
          btn.disabled = !canUseBooster(type);
          btn.setAttribute('aria-pressed', armedBooster === type ? 'true' : 'false');
          btn.hidden = !isV2;
        }
      });
    }
    function updateScore(value = units) {
      if (!targetEl) { return; }
      targetEl.textContent = targetUnits > 0
        ? format1(format1(text(root, 'progress'), Math.min(value, targetUnits)), targetUnits)
        : format1(text(root, 'score'), value);
    }
    function updateHud() {
      if (isV2 && movesEl) {
        movesEl.textContent = format1(text(root, 'moves-left'), Math.max(0, movesAllowed - movesUsed));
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
    function drawTileMarks(g, index, special) {
      g.clear();
      var px = cellSize, half = px / 2;
      var isSelected = !animating && index === selected;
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
    function drawTile(index, wave) {
      var tile = tiles[index];
      if (!tile || index >= board.length) { return; }
      var kind = (wave ? wave.board : board)[index];
      var key = TILE_KEYS[kind];
      var special = (wave ? wave.specials : specials)[index] || 0;
      var active = !animating && index === selected;
      var style = (active ? 1 : 0) + (focused && playing && index === cursor ? 2 : 0);
      if (tile.kind === kind && tile.special === special && tile.style === style) { return; }
      dirty = true;
      tile.style = style;
      tile.kind = kind;
      if (fx && fx.cached(tile, !special && !style)) { return; }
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
        tile.art.fill(active ? TILE_SELECTED_BG : TILE_BG);
      } else {
        window.HwMatch3FX.drawTileArt(tile.art, kind, cellSize, active ? TILE_SELECTED_BG : TILE_BG);
      }
      drawTileMarks(tile.marks, index, special);
      if (fx && !special && !style) { fx.storeTile(tile, app.renderer); }
    }
    function renderBoard(wave) {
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
          drawTile(i, wave);
        }
      }
    }
    function redrawTile(index) {
      if (!animating && index >= 0 && index < cells && tiles[index] && board.length === cells) { drawTile(index); }
    }
    function selectCell(index) {
      var previous = selected;
      selected = index;
      redrawTile(previous);
      redrawTile(selected);
      if (animating && fx.select) { fx.select(layer, index < 0 ? null : cellCenter(index), cellSize, TILE_SELECTED_BORDER); }
    }
    function clearTimer() { if (timerId) { window.clearInterval(timerId); timerId = 0; } }
    function clearHint() {
      if (hintPair) { dirty = true; hintPair.forEach(i => { tiles[i].node.rotation = 0; }); }
      hintPair = null;
      if (hintRing) { hintRing.clear(); }
    }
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
      if (won && fx && !shell.reducedMotion()) { fx.shower(movesAllowed - movesUsed, portrait); }
      if (stats) {
        showResult(isV2 ? format1(text(root, 'result-stars'), stats.stars)
          : format3(text(root, 'result'), stats.units, stats.cascades, stats.valid));
      } else {
        showResult(api.reasonText(root, data));
      }
      if (reward) {
        var points = Number.isInteger(data.points)
          ? (data.points > 0 ? format1(text(root, 'result-points'), data.points) : text(root, 'result-zero'))
          : '';
        api.rewardText(root, data, points, reward);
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
      api.finish(root, activeToken, journal).then(function (answer) {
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
          showResult(api.reasonText(root, data));
          window.setTimeout(sendFinish, waitMs);
          return;
        }
        finishing = false;
        showScreen('result', 'title');
        showResult(api.reasonText(root, data));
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
      countdown.stop();
      updateTime(0);
      if (animation) { animation.kill(); animation = null; }
      if (fx) { fx.reset(); }
      animating = false;
      updateScore();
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
      armedBooster = null;
      selectCell(-1);
      updateHud();
      var waitMs = Math.max(0, minSeconds * 1000 - (Date.now() - startAt));
      if (waitMs > 0) { window.setTimeout(sendFinish, waitMs); } else { sendFinish(); }
    }
    function animateMove(waves, action, a, b) {
      if (waves.some(w => !w)) { waves = []; }
      if (!fx || tiles.length !== cells || shell.reducedMotion() || (action === 'hammer' && !waves.length)) {
        if (waves.length || action === 'swap') { playCue('match'); }
        updateScore();
        afterMove();
        if (fx && playing) { fx.dissolve(canvas); }
        return;
      }
      animating = true;
      armedBooster = null;
      updateBoosterButtons();
      var shown = units - waves.reduce((sum, w) => sum + w.units, 0);
      animation = fx.play(tiles, size, waves, action, a, b, canvas, renderBoard, playCue, function (delta) {
        shown += delta;
        updateScore(shown);
      }, function () {
        animation = null;
        animating = false;
        updateScore();
        afterMove();
      }, isV2 && movesUsed === movesAllowed);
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
      var waves = [];
      function capture(gone, wave) { waves.push(wave); }
      var played = isV2
        ? HwMatch3.playV2(board, specials, engineState, size, kinds, a, b, capture)
        : HwMatch3.play(board, engineState, a, b, capture);
      if (played === null) {
        playCue('invalid');
        animateMove([], 'invalid', a, b);
        announceCell(cursor, false);
        return;
      }
      lastMoveMs = t;
      journal.push([a, b, t]);
      board = played.board;
      engineState = played.state;
      if (isV2) { specials = played.specials; }
      movesUsed += 1;
      units += played.units;
      updateHud();
      if (gainEl) { gainEl.textContent = text(root, 'matched'); }
      animateMove(waves, 'swap', a, b);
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
      updateBoosterButtons();
      if (queuedMove && playing && !finished && !paused) {
        var q = queuedMove;
        queuedMove = null;
        trySwap(q[0], q[1]);
        return;
      }
      queuedMove = null;
    }
    function applyBooster(type, cell) {
      if (!canUseBooster(type)) { return; }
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
      clearHint();
      var waves = [];
      var applied = HwMatch3.applyBoosterV2(board, specials, engineState, size, kinds, type, cell,
        function (gone, wave) { waves.push(wave); });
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
      updateHud();
      announceBooster(type);
      animateMove(waves, type, cell);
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
      if (selected === index) {
        selectCell(-1);
        announceCell(index, false);
        return;
      }
      var rowA = Math.floor(selected / size);
      var colA = selected % size;
      var rowB = Math.floor(index / size);
      var colB = index % size;
      if (selected < 0 || Math.abs(rowA - rowB) + Math.abs(colA - colB) !== 1) {
        selectCell(index);
        announceCell(index, true);
        return;
      }
      var a = selected, b = index;
      selectCell(-1);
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
      selectCell(-1);
      trySwap(index, target);
    }
    function startDeal(data) {
      var deal = data.deal || {};
      var seed = Number(deal.seed) || 0;
      if (seed < 1) {
        showResult(text(root, 'error'));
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
      offscreenPause = false;
      stage.resume();
      seq += 1;
      playing = true;
      if (gainEl) { gainEl.textContent = ''; }
      showScreen('play', 'title');
      updateScore();
      if (pauseBtn) {
        pauseBtn.setAttribute('aria-label', text(root, 'pause'));
        pauseBtn.setAttribute('aria-pressed', 'false');
      }
      startCountdown();
      if (document.hidden) { togglePause(); }
      showResult('');
      playBtn.hidden = true;
      againBtn.hidden = true;
      againBtn.disabled = true;
      if (retryBtn) { retryBtn.hidden = true; retryBtn.disabled = true; }
      clearHint();
      if (fx) { fx.reset(); }
      destroyTiles();
      var width = boardEl.clientWidth;
      if (width) { app.renderer.resize(width, width); }
      renderBoard();
      app.render();
      updateHud();
      if (gamePanel && canvas) {
        canvas.focus({ preventScroll: true });
        api.showPlayingStage(root);
      }
      if (!paused) { startTimer(); }
    }
    function startTimer() {
      clearTimer();
      timerId = window.setInterval(function () {
        if (!playing) { clearTimer(); return; }
        if (Date.now() - startAt >= durationMs) { finishGame(); return; }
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
      var level = levelEl?.querySelector('input:checked');
      try {
        await Promise.all([api.prepareStart(root), loadAssets?.()]);
        await prepareStage();
        if (!app) { throw new Error('Match three stage unavailable'); }
        var data = (await api.start(root, { level: level?.value ?? '1' }))?.body;
        if (!data || data.ok !== true) { showResult(api.reasonText(root, data)); return; }
        startDeal(data);
      } catch (error) {
        showResult(text(root, 'error'));
      } finally {
        starting = false;
        playBtn.disabled = false;
        if (!playing && gamePanel && !root.getAttribute('data-hw-game-refusal')) {
          playBtn.focus({ preventScroll: true });
        }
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
      if (name === '1' || name === '2' || name === '3') { onBoosterClick(BOOSTER_TYPES[Number(name) - 1]); return; }
      var next = neighborOf(cursor, name);
      if (next >= 0) { moveCursor(next); }
    }
    function handleShiftSwap(event) {
      if (!event.shiftKey || !playing || finished || paused) { return; }
      var target = neighborOf(cursor, SHIFT_DIRS[event.key.toLowerCase()]);
      if (target < 0) { return; }
      if (event.stopPropagation) { event.stopPropagation(); }
      if (event.preventDefault) { event.preventDefault(); }
      selectCell(-1);
      lastInputAt = Date.now();
      clearHint();
      trySwap(cursor, target);
    }
    function onBoosterClick(type) {
      if (!canUseBooster(type)) { return; }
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
        if (!app || !app.stage || !app.ticker) { throw new Error('stage unavailable'); }
        stage.pause();
        document.addEventListener('visibilitychange', function () {
          if (!playing || paused) { stage.pause(); }
        });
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
          if (fx) { app.ticker.remove(app.render, app); }
          app.ticker.add(function () {
            var curW = (app.screen && app.screen.width) || (app.renderer && app.renderer.width) || BOARD_PX;
            if (curW !== lastScreenW) { syncLayerScale(); }
            if (hintPair && !shell.reducedMotion()) {
              var sway = Math.sin(Date.now() / 280);
              hintRing.alpha = 0.45 + 0.3 * sway;
              tiles[hintPair[0]].node.rotation = sway * 0.095;
              tiles[hintPair[1]].node.rotation = -sway * 0.095;
            }
            if (fx && (dirty || animating || hintPair)) { app.render(); dirty = false; }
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
      });
    }
    function refocusBoard(event) {
      if (event.detail > 0 && playing && canvas) { canvas.focus({ preventScroll: true }); }
    }
    if (pauseBtn) {
      pauseBtn.addEventListener('click', function (event) {
        offscreenPause = false;
        togglePause();
        refocusBoard(event);
      });
    }
    if (typeof IntersectionObserver === 'function') {
      new IntersectionObserver(function ([entry]) {
        if (!playing) { return; }
        if (!entry.isIntersecting && !paused) {
          offscreenPause = true;
          togglePause();
        } else if (entry.isIntersecting && offscreenPause && !document.hidden) {
          offscreenPause = false;
          togglePause();
        }
      }).observe(boardEl);
    }
    function hide() {
      if (playing && !paused) { togglePause(); }
      if (fx && !playing) { fx.reset(); }
    }
    document.addEventListener('visibilitychange', function () {
      if (document.hidden) {
        offscreenPause = false;
        hide();
      }
    });
    if (window.addEventListener) { window.addEventListener('pagehide', hide); }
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
    updateHud();
    playBtn.addEventListener('click', requestStart);
    againBtn.addEventListener('click', requestStart);
    retryBtn?.addEventListener('click', sendFinish);
  }
  var roots = document.querySelectorAll('[data-hw-engage-game="match3"]');
  Array.prototype.forEach.call(roots, init);
})();
