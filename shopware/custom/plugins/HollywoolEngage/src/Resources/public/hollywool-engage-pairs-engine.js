// Pairs game engine: the deterministic model of the pairs rules, written once
// and shared by the page and the twin test. It owns the level ladder, the
// opening journal replay and the score row; the deal itself stays on the
// server, the page only replays what it played. In the browser it publishes
// window.HwPairs, in node it is the module.exports object. No DOM, no
// requests, no storage: pure functions over plain arrays.
(function () {
    'use strict';

    // The handcrafted level ladder of PairsRules: the grid grows from 4x3 over
    // 4x4 to 5x4, the preview shortens from 3250 ms towards 1800 ms and the
    // fifth level adds the error limit.
    var LEVELS = [
        null,
        { id: 1, cards: 12, showMs: 3250, errorLimit: 0 },
        { id: 2, cards: 16, showMs: 2750, errorLimit: 0 },
        { id: 3, cards: 20, showMs: 2250, errorLimit: 0 },
        { id: 4, cards: 20, showMs: 2000, errorLimit: 0 },
        { id: 5, cards: 20, showMs: 1800, errorLimit: 7 }
    ];
    var LEVEL_COUNT = 5;

    function levelConfig(levelId) {
        var id = Math.round(levelId);
        if (!isFinite(id)) {
            id = 1;
        }
        id = Math.max(1, Math.min(LEVEL_COUNT, id));
        return { id: id, cards: LEVELS[id].cards, showMs: LEVELS[id].showMs, errorLimit: LEVELS[id].errorLimit };
    }

    // The opening journal replay: a move is [card, t], every opening of a
    // closed card in order. Openings pair up two by two into attempts; two
    // equal pair numbers remove both cards, two different numbers close both
    // again and count one error. Broken journals answer null: a non list,
    // more than 1000 openings, a move of another shape, a card outside the
    // deck or an opening of a card that is open or already found.
    function simulateOpenings(deck, journal) {
        if (!Array.isArray(journal) || !Array.isArray(deck)) {
            return null;
        }
        if (journal.length > 1000) {
            return null;
        }
        var cardCount = deck.length;
        var state = [];
        for (var fill = 0; fill < cardCount; fill++) {
            state.push(0);
        }
        var matched = 0;
        var errors = 0;
        var moves = 0;
        var open = -1;
        for (var i = 0; i < journal.length; i++) {
            var move = journal[i];
            if (!Array.isArray(move) || move.length !== 2) {
                return null;
            }
            var card = move[0];
            var stamp = move[1];
            if (typeof card !== 'number' || !isFinite(card)
                || typeof stamp !== 'number' || !isFinite(stamp)
                || Math.floor(card) !== card || Math.floor(stamp) !== stamp) {
                return null;
            }
            if (card < 0 || card >= cardCount) {
                return null;
            }
            if (state[card] !== 0) {
                return null;
            }
            if (open === -1) {
                state[card] = 1;
                open = card;
                continue;
            }
            moves++;
            if (deck[open] === deck[card]) {
                state[open] = 2;
                state[card] = 2;
                matched++;
            } else {
                state[open] = 0;
                state[card] = 0;
                errors++;
            }
            open = -1;
        }
        return { matched: matched, errors: errors, moves: moves };
    }

    // Points of a full party, only the move count decides: best at pairs moves
    // or fewer, worst at double pairs or more, linear between, never above
    // best and never below worst. Best 0 or a worst above best keep the whole
    // game at 0.
    function score(moves, pairs, best, worst) {
        if (best <= 0 || worst > best) {
            return 0;
        }
        if (moves <= pairs) {
            return best;
        }
        if (moves >= 2 * pairs) {
            return worst;
        }
        var points = best - Math.round((best - worst) * (moves - pairs) / pairs);
        return Math.max(worst, Math.min(best, points));
    }

    var api = {
        LEVEL_COUNT: LEVEL_COUNT,
        levelConfig: levelConfig,
        simulateOpenings: simulateOpenings,
        score: score
    };

    if (typeof window !== 'undefined') {
        window.HwPairs = api;
    }
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
})();
