// Match three engine, the twin of the PHP server engine Match3Engine.php. Pure
// board math over the xorshift32 number stream: the same seed, the same moves,
// the same answers as the server, so the page can show every step instantly
// while the journal alone decides the units. No Phaser, no DOM, no requests:
// this file only computes. In the browser it publishes window.HwMatch3, in
// node it is the module.exports object.
(function () {
    'use strict';

    var SIZE = 8;
    var KINDS = 6;
    var CELLS = SIZE * SIZE;
    var MAX_SEED = 2147483647;
    var SPECIAL_NONE = 0;
    var SPECIAL_ROW = 1;
    var SPECIAL_COL = 2;
    var SPECIAL_BOMB = 3;
    var SPECIAL_COLOR = 4;
    var LEVEL_COUNT = 25;

    // The 25 handcrafted levels: [size, kinds, moves, targetUnits], index 0 is level 1.
    var V2_LEVELS = [
        [6, 5, 20, 24], [6, 5, 20, 27], [6, 5, 19, 31], [6, 5, 19, 34],
        [6, 5, 18, 38], [6, 5, 18, 42],
        [7, 6, 20, 48], [7, 6, 20, 52], [7, 6, 20, 56], [7, 6, 19, 60],
        [7, 6, 19, 64], [7, 6, 19, 68], [7, 6, 18, 72], [7, 6, 18, 76], [7, 6, 18, 80],
        [8, 6, 22, 85], [8, 6, 22, 90], [8, 6, 22, 95], [8, 6, 21, 100], [8, 6, 21, 105],
        [8, 6, 21, 110], [8, 6, 21, 115], [8, 6, 20, 120], [8, 6, 20, 128], [8, 6, 20, 135]
    ];

    // One xorshift32 step over a 32 bit state, the exact twin of the PHP step.
    function step(x) {
        x ^= x << 13; x >>>= 0;
        x ^= x >>> 17;
        x ^= x << 5; x >>>= 0;
        return x;
    }

    function kind(state) {
        return 1 + (state % KINDS);
    }

    // The opening board: the cells 0 to 63 draw the number stream in order, and
    // a cell keeps drawing until its kind completes no run of three with the
    // two cells to its left or the two cells above.
    function generate(seed) {
        if (!Number.isInteger(seed) || seed < 1 || seed > MAX_SEED) {
            throw new Error('Invalid match three seed.');
        }
        var board = [];
        var state = seed;
        for (var i = 0; i < CELLS; i++) {
            var row = Math.floor(i / SIZE);
            var col = i % SIZE;
            for (;;) {
                state = step(state);
                var value = kind(state);
                var horizontal = col >= 2 && board[i - 1] === value && board[i - 2] === value;
                var vertical = row >= 2 && board[i - SIZE] === value && board[i - 2 * SIZE] === value;
                if (!horizontal && !vertical) {
                    break;
                }
            }
            board.push(value);
        }
        return { board: board, state: state };
    }

    function validBoard(board) {
        if (!Array.isArray(board) || board.length !== CELLS) {
            return false;
        }
        for (var i = 0; i < CELLS; i++) {
            if (!Number.isInteger(board[i]) || board[i] < 1 || board[i] > KINDS) {
                return false;
            }
        }
        return true;
    }

    // Marks the runs of one direction: the lines of the board horizontally for
    // a vertical flag of false, the columns vertically for true.
    function markLine(board, matched, vertical) {
        for (var line = 0; line < SIZE; line++) {
            var run = 1;
            for (var pos = 1; pos <= SIZE; pos++) {
                var before = vertical ? (pos - 1) * SIZE + line : line * SIZE + (pos - 1);
                var at = pos < SIZE ? (vertical ? pos * SIZE + line : line * SIZE + pos) : -1;
                if (at >= 0 && board[at] === board[before]) {
                    run += 1;
                } else {
                    if (run >= 3) {
                        for (var k = pos - run; k < pos; k++) {
                            matched[vertical ? k * SIZE + line : line * SIZE + k] = true;
                        }
                    }
                    run = 1;
                }
            }
        }
    }

    // The cells of every run of three or more, horizontal or vertical, sorted
    // ascending without repeats, so an intersection of two runs counts once.
    function findMatches(board) {
        if (!validBoard(board)) {
            return [];
        }
        var matched = [];
        for (var i = 0; i < CELLS; i++) {
            matched.push(false);
        }
        markLine(board, matched, false);
        markLine(board, matched, true);
        var cells = [];
        for (var i = 0; i < CELLS; i++) {
            if (matched[i]) {
                cells.push(i);
            }
        }
        return cells;
    }

    // One move: neighbours only, the two tiles swap, and without a run the
    // answer is null. With a run the cascade loop runs: the run tiles clear,
    // every column falls with its order kept, the empty tops refill from the
    // number stream column by column from the left and inside a column from
    // the top, and every step counts its cleared tiles times its step number.
    function play(board, state, a, b, onClear) {
        if (!validBoard(board)
            || !Number.isInteger(state) || state < 1 || state > 0xFFFFFFFF
            || !Number.isInteger(a) || !Number.isInteger(b)) {
            return null;
        }
        if (a < 0 || a >= CELLS || b < 0 || b >= CELLS) {
            return null;
        }
        var rowA = Math.floor(a / SIZE);
        var colA = a % SIZE;
        var rowB = Math.floor(b / SIZE);
        var colB = b % SIZE;
        if (Math.abs(rowA - rowB) + Math.abs(colA - colB) !== 1) {
            return null;
        }
        var next = board.slice();
        var swap = next[a];
        next[a] = next[b];
        next[b] = swap;
        if (findMatches(next).length === 0) {
            return null;
        }
        var units = 0;
        var cascades = 0;
        for (;;) {
            var cells = findMatches(next);
            if (cells.length === 0) {
                break;
            }
            cascades += 1;
            units += cells.length * cascades;
            var gone = [];
            for (var g = 0; g < CELLS; g++) {
                gone.push(false);
            }
            for (var m = 0; m < cells.length; m++) {
                gone[cells[m]] = true;
            }
            var before = onClear && next.slice();
            for (var col = 0; col < SIZE; col++) {
                var survivors = [];
                for (var row = 0; row < SIZE; row++) {
                    if (!gone[row * SIZE + col]) {
                        survivors.push(next[row * SIZE + col]);
                    }
                }
                var missing = SIZE - survivors.length;
                for (var fill = 0; fill < missing; fill++) {
                    state = step(state);
                    next[fill * SIZE + col] = kind(state);
                }
                for (var drop = missing; drop < SIZE; drop++) {
                    next[drop * SIZE + col] = survivors[drop - missing];
                }
            }
            if (onClear) {
                onClear(gone, waveSnapshot(before, next, [], gone, SIZE, cascades));
            }
        }
        return { board: next, state: state, units: units, cascades: cascades };
    }

    // The v2 level sheet for one of the 25 handcrafted progression levels:
    // board size, tile kinds, move budget, unit target, the three star
    // thresholds and the booster stock, bit for bit the PHP twin sheet.
    function levelConfig(levelId) {
        if (!Number.isInteger(levelId) || levelId < 1 || levelId > LEVEL_COUNT) {
            throw new Error('Invalid match three v2 level.');
        }
        var row = V2_LEVELS[levelId - 1];
        var targetUnits = row[3];
        return {
            id: levelId,
            size: row[0],
            kinds: row[1],
            moves: row[2],
            targetUnits: targetUnits,
            stars: [targetUnits, Math.ceil(targetUnits * 1.35), Math.ceil(targetUnits * 1.75)],
            boosters: { hammer: 1, shuffle: 1, extraMoves: 1 }
        };
    }

    // The v2 opening board: the level sheet sizes the field, the cells draw the
    // number stream with no ready runs, the specials start empty, and a board
    // without any valid move is reshuffled deterministically.
    function generateV2(seed, levelId) {
        if (!Number.isInteger(seed) || seed < 1 || seed > MAX_SEED) {
            throw new Error('Invalid match three v2 seed.');
        }
        var cfg = levelConfig(levelId);
        var size = cfg.size;
        var kinds = cfg.kinds;
        var cells = size * size;
        var board = [];
        var state = seed;
        for (var i = 0; i < cells; i++) {
            var row = Math.floor(i / size);
            var col = i % size;
            for (;;) {
                state = step(state);
                var kindOf = 1 + (state % kinds);
                var badH = col >= 2 && board[i - 1] === kindOf && board[i - 2] === kindOf;
                var badV = row >= 2 && board[i - size] === kindOf && board[i - 2 * size] === kindOf;
                if (!badH && !badV) {
                    break;
                }
            }
            board.push(kindOf);
        }
        var specials = [];
        for (var z = 0; z < cells; z++) {
            specials.push(0);
        }
        if (findHintV2(board, specials, size, kinds) === null) {
            state = reshuffleV2(board, specials, state, size, kinds);
        }
        return { board: board, specials: specials, state: state, size: size, kinds: kinds, levelId: cfg.id };
    }

    // The v2 match scan: every run of three or more, horizontal and vertical,
    // grouped into connected components of same-kind cells, with the special a
    // component deserves: five or more a color bomb, a crossing a bomb, four a
    // row or column beam.
    function findMatchesV2(board, size, kinds) {
        if (!validV2Board(board, size, kinds)) {
            return { matched: [], groups: [] };
        }
        var cells = size * size;
        var runs = [];
        for (var r = 0; r < size; r++) {
            var c = 0;
            while (c < size) {
                var c2 = c;
                while (c2 + 1 < size && board[r * size + c2 + 1] === board[r * size + c]) {
                    c2 += 1;
                }
                if (c2 - c + 1 >= 3) {
                    var line = [];
                    for (var k = c; k <= c2; k++) {
                        line.push(r * size + k);
                    }
                    runs.push({ cells: line, len: c2 - c + 1, horizontal: true });
                }
                c = c2 + 1;
            }
        }
        for (var cV = 0; cV < size; cV++) {
            var rV = 0;
            while (rV < size) {
                var r2 = rV;
                while (r2 + 1 < size && board[(r2 + 1) * size + cV] === board[rV * size + cV]) {
                    r2 += 1;
                }
                if (r2 - rV + 1 >= 3) {
                    var column = [];
                    for (var kV = rV; kV <= r2; kV++) {
                        column.push(kV * size + cV);
                    }
                    runs.push({ cells: column, len: r2 - rV + 1, horizontal: false });
                }
                rV = r2 + 1;
            }
        }
        if (runs.length === 0) {
            return { matched: [], groups: [] };
        }
        var parent = [];
        for (var p = 0; p < cells; p++) {
            parent.push(p);
        }
        function find(x) {
            while (parent[x] !== x) {
                parent[x] = parent[parent[x]];
                x = parent[x];
            }
            return x;
        }
        var inH = [];
        var inV = [];
        for (var m = 0; m < cells; m++) {
            inH.push(false);
            inV.push(false);
        }
        for (var ri = 0; ri < runs.length; ri++) {
            var run = runs[ri];
            for (var ci = 0; ci < run.cells.length; ci++) {
                if (run.horizontal) {
                    inH[run.cells[ci]] = true;
                } else {
                    inV[run.cells[ci]] = true;
                }
            }
            for (var k2 = 1; k2 < run.cells.length; k2++) {
                var ra = find(run.cells[0]);
                var rb = find(run.cells[k2]);
                if (ra !== rb) {
                    parent[rb] = ra;
                }
            }
        }
        var components = new Map();
        for (var rk = 0; rk < runs.length; rk++) {
            var root = find(runs[rk].cells[0]);
            if (!components.has(root)) {
                components.set(root, []);
            }
            components.get(root).push(runs[rk]);
        }
        var groups = [];
        var matched = [];
        components.forEach(function (payload) {
            var cellSet = [];
            var seen = [];
            var crossed = false;
            var maxLen = 0;
            var longestHorizontal = true;
            for (var i2 = 0; i2 < payload.length; i2++) {
                var one = payload[i2];
                for (var j2 = 0; j2 < one.cells.length; j2++) {
                    var cell = one.cells[j2];
                    if (!seen[cell]) {
                        seen[cell] = true;
                        cellSet.push(cell);
                    }
                    if (inH[cell] && inV[cell]) {
                        crossed = true;
                    }
                }
                if (one.len > maxLen) {
                    maxLen = one.len;
                    longestHorizontal = one.horizontal;
                }
            }
            cellSet.sort(function (x, y) { return x - y; });
            for (var a2 = 0; a2 < cellSet.length; a2++) {
                matched.push(cellSet[a2]);
            }
            var special = SPECIAL_NONE;
            if (maxLen >= 5) {
                special = SPECIAL_COLOR;
            } else if (crossed) {
                special = SPECIAL_BOMB;
            } else if (maxLen >= 4) {
                special = longestHorizontal ? SPECIAL_ROW : SPECIAL_COL;
            }
            groups.push({ cells: cellSet, kind: board[cellSet[0]], special: special });
        });
        groups.sort(function (one, two) { return one.cells[0] - two.cells[0]; });
        matched.sort(function (x, y) { return x - y; });
        return { matched: matched, groups: groups };
    }

    // One v2 move: the swap happens on board and specials, a special swap combo
    // always fires, and otherwise a swap without a run reverts to null. Every
    // wave clears its tiles, detonates cleared specials in a queue, counts its
    // tiles times its wave number, lets the columns fall and refills from the
    // stream until no run remains.
    function playV2(board, specials, state, size, kinds, a, b, onClear) {
        var cells = size * size;
        if (!validV2Board(board, size, kinds) || !validV2Specials(specials, size)
            || !Number.isInteger(state) || state < 1 || state > 0xFFFFFFFF
            || !Number.isInteger(a) || !Number.isInteger(b)
            || a < 0 || a >= cells || b < 0 || b >= cells) {
            return null;
        }
        var ra = Math.floor(a / size);
        var ca = a % size;
        var rb = Math.floor(b / size);
        var cb = b % size;
        if (Math.abs(ra - rb) + Math.abs(ca - cb) !== 1) {
            return null;
        }
        var next = board.slice();
        var marks = specials.slice();
        var swap = next[a]; next[a] = next[b]; next[b] = swap;
        var swapM = marks[a]; marks[a] = marks[b]; marks[b] = swapM;

        var run = { board: next, marks: marks, state: state, units: 0, waves: 0, spawned: 0, onClear: onClear };
        var combo = comboV2(marks, a, b);
        if (combo !== null) {
            run.waves = 1;
            var gone = [];
            for (var g1 = 0; g1 < cells; g1++) {
                gone.push(false);
            }
            var comboGone = comboCellsV2(combo, next, marks, size);
            for (var g2 = 0; g2 < comboGone.length; g2++) {
                gone[comboGone[g2]] = true;
            }
            detonateV2(gone, marks, next, size, [a, b], []);
            run.units += countGone(gone);
            settleV2(run, gone, size, kinds, [], combo);
        } else {
            var scan = findMatchesV2(next, size, kinds);
            if (scan.groups.length === 0) {
                return null;
            }
        }
        cascadeV2(run, size, kinds, a, b);

        return { board: run.board, specials: run.marks, state: run.state, units: run.units, cascades: run.waves, spawned: run.spawned };
    }

    // One booster use. The hammer removes one tile with its detonation and the
    // full cascade after it; the shuffle mixes the pairs until the board has no
    // immediate run and keeps a valid move. Neither spends a move.
    function applyBoosterV2(board, specials, state, size, kinds, boosterType, cell, onClear) {
        if (!validV2Board(board, size, kinds) || !validV2Specials(specials, size)
            || !Number.isInteger(state) || state < 1 || state > 0xFFFFFFFF) {
            return null;
        }
        if (boosterType === 'hammer') {
            var cells = size * size;
            if (!Number.isInteger(cell) || cell < 0 || cell >= cells) {
                return null;
            }
            var run = { board: board.slice(), marks: specials.slice(), state: state, units: 0, waves: 1, spawned: 0, onClear: onClear };
            var gone = [];
            for (var g3 = 0; g3 < cells; g3++) {
                gone.push(false);
            }
            gone[cell] = true;
            detonateV2(gone, run.marks, run.board, size, [], []);
            run.units = countGone(gone);
            settleV2(run, gone, size, kinds);
            cascadeV2(run, size, kinds, null, null);
            return { board: run.board, specials: run.marks, state: run.state, units: run.units, cascades: run.waves };
        }
        if (boosterType === 'shuffle') {
            var next = board.slice();
            var marks = specials.slice();
            var nextState = reshuffleV2(next, marks, state, size, kinds);
            return { board: next, specials: marks, state: nextState, units: 0, cascades: 0 };
        }
        return null;
    }

    // The first playable swap of the board, cells scanned in order with the
    // right neighbour before the lower one, or null on a dead board. The probe
    // state only matters for refills, never for the answer being null, so one
    // stands in for the real stream.
    function findHintV2(board, specials, size, kinds) {
        if (!validV2Board(board, size, kinds) || !validV2Specials(specials, size)) {
            return null;
        }
        var cells = size * size;
        for (var i = 0; i < cells; i++) {
            var col = i % size;
            var row = Math.floor(i / size);
            if (col + 1 < size && playV2(board, specials, 1, size, kinds, i, i + 1) !== null) {
                return [i, i + 1];
            }
            if (row + 1 < size && playV2(board, specials, 1, size, kinds, i, i + size) !== null) {
                return [i, i + size];
            }
        }
        return null;
    }

    function comboV2(marks, a, b) {
        var sa = marks[a];
        var sb = marks[b];
        if (sa === 0 && sb === 0) {
            return null;
        }
        if (sa === SPECIAL_COLOR && sb === SPECIAL_COLOR) {
            return { kind: 'all' };
        }
        if (sa === SPECIAL_COLOR || sb === SPECIAL_COLOR) {
            var bombPos = sa === SPECIAL_COLOR ? a : b;
            return { kind: 'color', bomb: bombPos, partner: bombPos === a ? b : a };
        }
        if (sa !== SPECIAL_BOMB && sb !== SPECIAL_BOMB) {
            return { kind: 'cross', center: b };
        }
        if (sa === SPECIAL_BOMB && sb === SPECIAL_BOMB) {
            return { kind: 'square', center: b };
        }
        return { kind: 'cross3', center: b };
    }

    // The cells a special swap combo clears before any chain reaction.
    function comboCellsV2(combo, board, marks, size) {
        var cells = size * size;
        var out = [];
        if (combo.kind === 'all') {
            for (var i = 0; i < cells; i++) {
                out.push(i);
            }
            return out;
        }
        if (combo.kind === 'color') {
            var bombPos = combo.bomb;
            var partnerPos = combo.partner;
            var partnerKind = board[partnerPos];
            out.push(bombPos);
            out.push(partnerPos);
            for (var c = 0; c < cells; c++) {
                if (board[c] === partnerKind) {
                    out.push(c);
                }
            }
            var partnerSpecial = marks[partnerPos];
            if (partnerSpecial >= SPECIAL_ROW && partnerSpecial <= SPECIAL_COLOR) {
                var effects = effectV2(partnerSpecial, partnerPos, board, size);
                for (var e = 0; e < effects.length; e++) {
                    out.push(effects[e]);
                }
            }
            return out;
        }
        var center = combo.center;
        var rowB = Math.floor(center / size);
        var colB = center % size;
        if (combo.kind === 'cross') {
            for (var cx = 0; cx < size; cx++) {
                out.push(rowB * size + cx);
                out.push(cx * size + colB);
            }
        } else if (combo.kind === 'cross3') {
            for (var ry = Math.max(0, rowB - 1); ry <= Math.min(size - 1, rowB + 1); ry++) {
                for (var cx3 = 0; cx3 < size; cx3++) {
                    out.push(ry * size + cx3);
                }
            }
            for (var cx4 = Math.max(0, colB - 1); cx4 <= Math.min(size - 1, colB + 1); cx4++) {
                for (var ry4 = 0; ry4 < size; ry4++) {
                    out.push(ry4 * size + cx4);
                }
            }
        } else {
            for (var ry5 = Math.max(0, rowB - 2); ry5 <= Math.min(size - 1, rowB + 2); ry5++) {
                for (var cx5 = Math.max(0, colB - 2); cx5 <= Math.min(size - 1, colB + 2); cx5++) {
                    out.push(ry5 * size + cx5);
                }
            }
        }
        return out;
    }

    // The cells one special clears from its position: a row, a column, the
    // square around it, or every tile of its own kind for the color bomb.
    function effectV2(special, cell, board, size) {
        var cells = size * size;
        var row = Math.floor(cell / size);
        var col = cell % size;
        var targets = [];
        if (special === SPECIAL_ROW) {
            for (var cx = 0; cx < size; cx++) {
                targets.push(row * size + cx);
            }
        } else if (special === SPECIAL_COL) {
            for (var ry = 0; ry < size; ry++) {
                targets.push(ry * size + col);
            }
        } else if (special === SPECIAL_BOMB) {
            for (var ry2 = Math.max(0, row - 1); ry2 <= Math.min(size - 1, row + 1); ry2++) {
                for (var cx2 = Math.max(0, col - 1); cx2 <= Math.min(size - 1, col + 1); cx2++) {
                    targets.push(ry2 * size + cx2);
                }
            }
        } else if (special === SPECIAL_COLOR) {
            for (var i = 0; i < cells; i++) {
                if (board[i] === board[cell]) {
                    targets.push(i);
                }
            }
        }
        return targets;
    }

    // The chain reaction: every cleared tile that already carried a special
    // fires its effect, the tiles it clears fire in turn, and a fired map keeps
    // the queue from looping. The swapped tiles of a combo never fire again,
    // and the specials a wave just spawned are never cleared in that wave.
    function detonateV2(gone, specials, board, size, noTrigger, noClear) {
        var cells = size * size;
        var fired = [];
        for (var f = 0; f < cells; f++) {
            fired.push(false);
        }
        var queue = [];
        for (var i = 0; i < cells; i++) {
            if (gone[i] && specials[i] >= SPECIAL_ROW && specials[i] <= SPECIAL_COLOR && noTrigger.indexOf(i) === -1) {
                queue.push(i);
            }
        }
        while (queue.length > 0) {
            var cell = queue.shift();
            if (fired[cell]) {
                continue;
            }
            fired[cell] = true;
            var targets = effectV2(specials[cell], cell, board, size);
            for (var t = 0; t < targets.length; t++) {
                var target = targets[t];
                if (gone[target] || noClear.indexOf(target) !== -1) {
                    continue;
                }
                gone[target] = true;
                if (specials[target] >= SPECIAL_ROW && specials[target] <= SPECIAL_COLOR
                    && !fired[target] && noTrigger.indexOf(target) === -1) {
                    queue.push(target);
                }
            }
        }
    }

    // Distance in rows by destination. The new tiles start in consecutive rows above the board.
    function waveSnapshot(before, board, marks, gone, size, number, births, combo) {
        var drop = [];
        for (var x = 0; x < size; x++) {
            var gaps = 0;
            for (var i = board.length - size + x; i >= 0; i -= size) {
                if (gone[i]) { gaps++; }
                else { drop[i + gaps * size] = gaps; }
            }
            for (var y = 0; y < gaps; y++) { drop[y * size + x] = gaps; }
        }
        return {
            before: before, board: board.slice(), specials: marks.slice(), gone: gone,
            drop: drop, births: births || [], combo: combo, units: countGone(gone) * number
        };
    }

    // Gravity and refill after a wave: every column keeps the order of its
    // surviving kind and special pairs, and the empty tops draw new kinds from
    // the stream top to bottom with no special.
    function settleV2(run, gone, size, kinds, births, combo) {
        var before = run.onClear && run.board.slice();
        for (var cx = 0; cx < size; cx++) {
            var keep = [];
            for (var ry = 0; ry < size; ry++) {
                var idx = ry * size + cx;
                if (!gone[idx]) {
                    keep.push([run.board[idx], run.marks[idx]]);
                }
            }
            var vacant = size - keep.length;
            for (var top = 0; top < vacant; top++) {
                run.state = step(run.state);
                run.board[top * size + cx] = 1 + (run.state % kinds);
                run.marks[top * size + cx] = 0;
            }
            for (var ry2 = vacant; ry2 < size; ry2++) {
                run.board[ry2 * size + cx] = keep[ry2 - vacant][0];
                run.marks[ry2 * size + cx] = keep[ry2 - vacant][1];
            }
        }
        if (run.onClear) {
            run.onClear(gone, waveSnapshot(before, run.board, run.marks, gone, size, run.waves, births, combo));
        }
    }

    // The match waves after the first: each wave groups the runs, spawns the
    // deserved specials on the swap cells of the opening wave or the lowest
    // cell otherwise, clears the rest, detonates, counts and settles, until no
    // run is left.
    function cascadeV2(run, size, kinds, swapA, swapB) {
        var cells = size * size;
        for (;;) {
            var scan = findMatchesV2(run.board, size, kinds);
            if (scan.groups.length === 0) {
                break;
            }
            run.waves += 1;
            var gone = [];
            for (var g = 0; g < cells; g++) {
                gone.push(false);
            }
            var spawnCells = [];
            var births = run.onClear && [];
            for (var gi = 0; gi < scan.groups.length; gi++) {
                var group = scan.groups[gi];
                if (group.special === SPECIAL_NONE) {
                    for (var c = 0; c < group.cells.length; c++) {
                        gone[group.cells[c]] = true;
                    }
                    continue;
                }
                var spawnCell = group.cells[0];
                if (run.waves === 1 && swapB !== null && group.cells.indexOf(swapB) !== -1) {
                    spawnCell = swapB;
                } else if (run.waves === 1 && swapA !== null && group.cells.indexOf(swapA) !== -1) {
                    spawnCell = swapA;
                }
                run.marks[spawnCell] = group.special;
                run.spawned += 1;
                spawnCells.push(spawnCell);
                if (births) { births.push({ at: spawnCell, cells: group.cells, special: group.special }); }
                for (var c2 = 0; c2 < group.cells.length; c2++) {
                    if (group.cells[c2] !== spawnCell) {
                        gone[group.cells[c2]] = true;
                    }
                }
            }
            detonateV2(gone, run.marks, run.board, size, [], spawnCells);
            var cleared = countGone(gone);
            if (cleared === 0) {
                break;
            }
            run.units += cleared * run.waves;
            settleV2(run, gone, size, kinds, births);
        }
    }

    function countGone(gone) {
        var cleared = 0;
        for (var i = 0; i < gone.length; i++) {
            if (gone[i]) {
                cleared += 1;
            }
        }
        return cleared;
    }

    // The deterministic reshuffle: sixteen Fisher-Yates passes over the kind and
    // special pairs, the first pass without a run and with a valid move wins,
    // and a stubborn board tries single adjacent swaps before giving up.
    function reshuffleV2(board, specials, state, size, kinds) {
        var cells = size * size;
        var settled = false;
        for (var attempt = 0; attempt < 16 && !settled; attempt++) {
            for (var i = cells - 1; i >= 1; i--) {
                state = step(state);
                var j = state % (i + 1);
                var swapB = board[i]; board[i] = board[j]; board[j] = swapB;
                var swapS = specials[i]; specials[i] = specials[j]; specials[j] = swapS;
            }
            var scan = findMatchesV2(board, size, kinds);
            if (scan.groups.length === 0 && findHintV2(board, specials, size, kinds) !== null) {
                settled = true;
            }
        }
        if (settled) {
            return state;
        }
        for (var a = 0; a + 1 < cells; a++) {
            if ((a % size) + 1 >= size) {
                continue;
            }
            var swapA = board[a]; board[a] = board[a + 1]; board[a + 1] = swapA;
            var swapM = specials[a]; specials[a] = specials[a + 1]; specials[a + 1] = swapM;
            var scan2 = findMatchesV2(board, size, kinds);
            if (scan2.groups.length === 0 && findHintV2(board, specials, size, kinds) !== null) {
                return state;
            }
            var swapA2 = board[a]; board[a] = board[a + 1]; board[a + 1] = swapA2;
            var swapM2 = specials[a]; specials[a] = specials[a + 1]; specials[a + 1] = swapM2;
        }
        // Deterministic fallback: rebuild a zero-match playable board while keeping specials in place.
        for (var k = 0; k < cells; k++) {
            var row = Math.floor(k / size);
            var col = k % size;
            var leftBlock = col >= 2 && board[k - 1] === board[k - 2] ? board[k - 1] : 0;
            var upBlock = row >= 2 && board[k - size] === board[k - 2 * size] ? board[k - size] : 0;
            state = step(state);
            var pick = (state % kinds) + 1;
            for (var offset = 0; offset < kinds; offset++) {
                var candidate = ((pick - 1 + offset) % kinds) + 1;
                if (candidate !== leftBlock && candidate !== upBlock) {
                    board[k] = candidate;
                    break;
                }
            }
        }
        if (findHintV2(board, specials, size, kinds) === null && size >= 3 && kinds >= 3) {
            var chosen = board[0];
            var other = (chosen % kinds) + 1;
            var alt = ((chosen + 1) % kinds) + 1;
            board[1] = chosen;
            board[2] = other;
            board[size] = other;
            board[size + 1] = alt;
            board[size + 2] = chosen;
            if (size >= 4 && board[3] === other) {
                board[3] = alt;
            }
            if (size >= 4 && board[size + 3] === chosen) {
                board[size + 3] = alt;
            }
            if (size >= 3 && board[2 * size + 2] === chosen) {
                board[2 * size + 2] = alt;
            }
            if (size >= 3 && board[2 * size] === other) {
                board[2 * size] = alt;
            }
            if (size >= 3 && board[2 * size + 1] === alt) {
                board[2 * size + 1] = chosen;
            }
        }
        return state;
    }

    function validV2Board(board, size, kinds) {
        var cells = size * size;
        if (!Number.isInteger(size) || size < 2 || size > 12
            || !Number.isInteger(kinds) || kinds < 2 || kinds > 8
            || !Array.isArray(board) || board.length !== cells) {
            return false;
        }
        for (var i = 0; i < cells; i++) {
            if (!Number.isInteger(board[i]) || board[i] < 1 || board[i] > kinds) {
                return false;
            }
        }
        return true;
    }

    function validV2Specials(specials, size) {
        var cells = size * size;
        if (!Array.isArray(specials) || specials.length !== cells) {
            return false;
        }
        for (var i = 0; i < cells; i++) {
            if (!Number.isInteger(specials[i]) || specials[i] < SPECIAL_NONE || specials[i] > SPECIAL_COLOR) {
                return false;
            }
        }
        return true;
    }

    var api = {
        SIZE: SIZE,
        KINDS: KINDS,
        SPECIAL_NONE: SPECIAL_NONE,
        SPECIAL_ROW: SPECIAL_ROW,
        SPECIAL_COL: SPECIAL_COL,
        SPECIAL_BOMB: SPECIAL_BOMB,
        SPECIAL_COLOR: SPECIAL_COLOR,
        LEVEL_COUNT: LEVEL_COUNT,
        step: step,
        generate: generate,
        findMatches: findMatches,
        play: play,
        levelConfig: levelConfig,
        generateV2: generateV2,
        findMatchesV2: findMatchesV2,
        playV2: playV2,
        applyBoosterV2: applyBoosterV2,
        findHintV2: findHintV2
    };

    if (typeof window !== 'undefined') {
        window.HwMatch3 = api;
    }
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
})();
