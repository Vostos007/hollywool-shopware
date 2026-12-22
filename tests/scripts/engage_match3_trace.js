// Match three trace tool (order S8-A), the Node twin of
// EngageMatch3Trace.php: replays one party on the JavaScript engine and prints
// the same JSON trace, letter by letter, so the twin test can compare the two
// engines over many seeds and moves.
//
// Usage: node engage_match3_trace.js <seed> "a,b;a,b;..."
//     or: node engage_match3_trace.js --v2 <levelId> <seed> "a,b;-1,cell;-2,0"
// The moves string is optional, an empty string means a party without moves.
// The v2 ops carry swaps as "a,b", a hammer as "-1,cell", a shuffle as "-2,0"
// and extra moves as "-3,0".

'use strict';

var path = require('path');
var root = path.resolve(__dirname, '..', '..');
var engine = require(path.join(
    root,
    'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-match3-engine.js'
));

var argv = process.argv.slice(2);
var usage = 'usage: node engage_match3_trace.js <seed> "a,b;a,b;..." | --v2 <levelId> <seed> "a,b;-1,cell;-2,0"\n';

function parseOps(raw) {
    var ops = [];
    if ((raw || '') !== '') {
        var pairs = raw.split(';');
        for (var p = 0; p < pairs.length; p++) {
            var cells = pairs[p].split(',');
            if (cells.length !== 2 || !/^-?[0-9]+$/.test(cells[0]) || !/^-?[0-9]+$/.test(cells[1])) {
                process.stderr.write('bad move: ' + pairs[p] + '\n');
                process.exit(2);
            }
            ops.push([parseInt(cells[0], 10), parseInt(cells[1], 10)]);
        }
    }
    return ops;
}

if (argv[0] === '--v2') {
    if (argv.length < 3 || !/^[0-9]+$/.test(argv[1]) || !/^[0-9]+$/.test(argv[2])) {
        process.stderr.write(usage);
        process.exit(2);
    }
    var levelId = parseInt(argv[1], 10);
    var seed = parseInt(argv[2], 10);
    var ops = parseOps(argv[3]);

    var generated = engine.generateV2(seed, levelId);
    var board = generated.board;
    var specials = generated.specials;
    var state = generated.state;
    var size = generated.size;
    var kinds = generated.kinds;
    var trace = {
        seed: seed,
        levelId: levelId,
        generateV2: {
            board: board,
            specials: specials,
            state: state,
            size: size,
            kinds: kinds
        },
        moves: []
    };
    for (var i = 0; i < ops.length; i++) {
        var op = ops[i][0];
        var arg = ops[i][1];
        if (op >= 0) {
            var played = engine.playV2(board, specials, state, size, kinds, op, arg);
            if (played === null) {
                trace.moves.push(null);
                continue;
            }
            trace.moves.push({
                board: played.board,
                specials: played.specials,
                state: played.state,
                units: played.units,
                cascades: played.cascades,
                spawned: played.spawned
            });
            board = played.board;
            specials = played.specials;
            state = played.state;
            continue;
        }
        if (op === -3) {
            trace.moves.push({ extraMoves: 5 });
            continue;
        }
        var applied = engine.applyBoosterV2(board, specials, state, size, kinds, op === -1 ? 'hammer' : 'shuffle', op === -1 ? arg : -1);
        if (applied === null) {
            trace.moves.push(null);
            continue;
        }
        trace.moves.push({
            board: applied.board,
            specials: applied.specials,
            state: applied.state,
            units: applied.units,
            cascades: applied.cascades
        });
        board = applied.board;
        specials = applied.specials;
        state = applied.state;
    }
    process.stdout.write(JSON.stringify(trace) + '\n');
    process.exit(0);
}

if (argv.length < 1 || !/^[0-9]+$/.test(argv[0])) {
    process.stderr.write(usage);
    process.exit(2);
}
var seedV1 = parseInt(argv[0], 10);
var moves = parseOps(argv[1]);

var generatedV1 = engine.generate(seedV1);
var boardV1 = generatedV1.board;
var stateV1 = generatedV1.state;
var traceV1 = {
    seed: seedV1,
    generate: { board: boardV1, state: stateV1 },
    moves: []
};
for (var m = 0; m < moves.length; m++) {
    var playedV1 = engine.play(boardV1, stateV1, moves[m][0], moves[m][1]);
    if (playedV1 === null) {
        traceV1.moves.push(null);
        continue;
    }
    traceV1.moves.push({
        board: playedV1.board,
        state: playedV1.state,
        units: playedV1.units,
        cascades: playedV1.cascades
    });
    boardV1 = playedV1.board;
    stateV1 = playedV1.state;
}

process.stdout.write(JSON.stringify(traceV1) + '\n');
