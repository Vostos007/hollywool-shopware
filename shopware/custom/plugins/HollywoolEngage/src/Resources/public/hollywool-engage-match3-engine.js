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
    function play(board, state, a, b) {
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
        }
        return { board: next, state: state, units: units, cascades: cascades };
    }

    var api = {
        SIZE: SIZE,
        KINDS: KINDS,
        step: step,
        generate: generate,
        findMatches: findMatches,
        play: play
    };

    if (typeof window !== 'undefined') {
        window.HwMatch3 = api;
    }
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
})();
