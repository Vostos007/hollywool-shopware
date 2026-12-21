// Match three trace tool (order S8-A), the Node twin of
// EngageMatch3Trace.php: replays one party on the JavaScript engine and prints
// the same JSON trace, letter by letter, so the twin test can compare the two
// engines over many seeds and moves.
//
// Usage: node engage_match3_trace.js <seed> "a,b;a,b;..."
// The moves string is optional, an empty string means a party without moves.

'use strict';

var path = require('path');
var root = path.resolve(__dirname, '..', '..');
var engine = require(path.join(
    root,
    'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-match3-engine.js'
));

var argv = process.argv.slice(2);
if (argv.length < 1 || !/^[0-9]+$/.test(argv[0])) {
    process.stderr.write('usage: node engage_match3_trace.js <seed> "a,b;a,b;..."\n');
    process.exit(2);
}
var seed = parseInt(argv[0], 10);
var moves = [];
if ((argv[1] || '') !== '') {
    var pairs = argv[1].split(';');
    for (var p = 0; p < pairs.length; p++) {
        var cells = pairs[p].split(',');
        if (cells.length !== 2 || !/^[0-9]+$/.test(cells[0]) || !/^[0-9]+$/.test(cells[1])) {
            process.stderr.write('bad move: ' + pairs[p] + '\n');
            process.exit(2);
        }
        moves.push([parseInt(cells[0], 10), parseInt(cells[1], 10)]);
    }
}

var generated = engine.generate(seed);
var board = generated.board;
var state = generated.state;
var trace = {
    seed: seed,
    generate: { board: board, state: state },
    moves: []
};
for (var i = 0; i < moves.length; i++) {
    var played = engine.play(board, state, moves[i][0], moves[i][1]);
    if (played === null) {
        trace.moves.push(null);
        continue;
    }
    trace.moves.push({
        board: played.board,
        state: played.state,
        units: played.units,
        cascades: played.cascades
    });
    board = played.board;
    state = played.state;
}

process.stdout.write(JSON.stringify(trace) + '\n');
